<?php

namespace App\Controller;

use App\Entity\Colonne;
use App\Entity\Projet;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use App\Repository\ColonneRepository;
use App\Repository\MembreProjetRepository;
use App\Repository\ProjetRepository;
use App\Repository\SprintRepository;
use App\Repository\TacheRepository;
use App\Service\ProjetService;
use App\Service\TacheService;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Form;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;

/**
 * Kanban (/home/kanban et /home/kanban/projet-{id}) : création de tâches
 * (par colonne, modale) et de colonnes ouverte aux membres du projet et à
 * l'admin, édition et suppression gardées par tâche, déplacement d'une
 * tâche entre colonnes (drag-and-drop, 204/403/422/404 en JSON court).
 * Sans projet-id : redirection vers le premier projet actif.
 */
final class KanbanController extends AbstractController
{
    /**
     * Têtes des colonnes connues (libellé d'origine du kanban): classe CSS
     * et icône. Les autres colonnes reçoivent une classe kb-tag--slug neutre.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const TETES = [
        'À faire' => ['kb-tag--todo', 'bi-arrow-right'],
        'A faire' => ['kb-tag--todo', 'bi-arrow-right'],
        'En cours' => ['kb-tag--doing', 'bi-clock'],
        'Terminés' => ['kb-tag--done', 'bi-check-lg'],
    ];

    /**
     * Messages d'erreur racine du jeton invalide (listener CSRF de Symfony):
     * fr (locale de l'app) et en (message défaut si le catalogue manque).
     */
    private const JETONS_INVALIDES = [
        'Le jeton CSRF est invalide. Veuillez renvoyer le formulaire.',
        'The CSRF token is invalid. Please try to resubmit the form.',
    ];

    #[Route('/home/kanban', name: 'app_kanban')]
    public function index(
        Request $request,
        TacheService $tacheService,
        ColonneRepository $colonneRepository,
        TacheRepository $tacheRepository,
        MembreProjetRepository $membreProjetRepository,
        SprintRepository $sprintRepository,
        ProjetRepository $projetRepository,
    ): Response {
        $user = $this->requireUtilisateur();
        $projet = $this->premierProjetActif($projetRepository, $user);

        if (null !== $projet) {
            // L'URL doit refléter le projet affiché.
            return $this->redirectToRoute('app_kanban_projet', ['id' => $projet->getId()]);
        }

        return $this->rendu($request, $projet, $user, $tacheService, $colonneRepository, $tacheRepository, $membreProjetRepository, $sprintRepository, 'app_kanban', []);
    }

    /**
     * Kanban du projet choisi : 403 si non-membre non-admin, 404 si projet
     * archivé ou inconnu.
     */
    #[Route('/home/kanban/projet-{id}', name: 'app_kanban_projet', requirements: ['id' => '\d+'])]
    public function projet(
        Request $request,
        Projet $projet,
        ProjetService $projetService,
        TacheService $tacheService,
        ColonneRepository $colonneRepository,
        TacheRepository $tacheRepository,
        MembreProjetRepository $membreProjetRepository,
        SprintRepository $sprintRepository,
    ): Response {
        $user = $this->requireUtilisateur();

        if (!$projetService->peutVoir($projet, $user)) {
            throw $this->createAccessDeniedException();
        }

        if ($projet->isArchive()) {
            throw $this->createNotFoundException();
        }

        return $this->rendu($request, $projet, $user, $tacheService, $colonneRepository, $tacheRepository, $membreProjetRepository, $sprintRepository, 'app_kanban_projet', ['id' => $projet->getId()]);
    }

    /**
     * Déplacement d'une tâche (drop du drag-and-drop) : réponse courte
     * (statut + message) sur tous les cas, le JS en fait le rollback et le toast.
     */
    #[Route('/home/kanban/projet-{id}/tache/{tacheId}/deplacer', name: 'app_kanban_deplacer', methods: ['POST'], requirements: ['id' => '\d+', 'tacheId' => '\d+'])]
    public function deplacer(
        Request $request,
        Projet $projet,
        #[MapEntity(id: 'tacheId')]
        Tache $tache,
        ProjetService $projetService,
        TacheService $tacheService,
        ColonneRepository $colonneRepository,
        TacheRepository $tacheRepository,
    ): Response {
        $user = $this->requireUtilisateur();
        $paramsRoute = ['id' => $projet->getId()];
        $echec = fn (string $message, int $statut) => $this->jsonDeplacement($message, $statut, $request, 'app_kanban_projet', $paramsRoute);

        if (!$projetService->peutVoir($projet, $user)) {
            return $echec('Action non autorisée.', Response::HTTP_FORBIDDEN);
        }

        if ($projet->isArchive()) {
            return $echec('Projet archivé.', Response::HTTP_NOT_FOUND);
        }

        // La tâche déplacée doit être sur le board de ce projet (FK colonne).
        if ($tache->getColonne()->getProjet()->getId() !== $projet->getId()) {
            return $echec('Tâche introuvable.', Response::HTTP_NOT_FOUND);
        }

        $form = $this->container->get('form.factory')
            ->createNamedBuilder('tache_'.$tache->getId().'_deplacer', FormType::class, null, ['csrf_field_name' => '_csrf_token', 'allow_extra_fields' => true])
            ->add('colonne', IntegerType::class)
            ->add('position', TextType::class)
            ->getForm();
        $form->handleRequest($request);

        if (!$form->isValid()) {
            $message = $this->estJetonInvalide($form) ? 'Requête invalide.' : 'Déplacement refusé.';

            return $echec($message, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $cible = $colonneRepository->find((int) $form->get('colonne')->getData());

        if (null === $cible) {
            return $echec("Cette colonne n'existe plus.", Response::HTTP_NOT_FOUND);
        }

        if ($cible->getProjet()->getId() !== $projet->getId()) {
            return $echec('Colonne invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $position = (string) $form->get('position')->getData();
        $avant = null;

        if ('fin' !== $position) {
            if (!ctype_digit($position)) {
                return $echec('Position invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $avant = $tacheRepository->find((int) $position);

            if (null === $avant) {
                return $echec("Cette tâche n'existe plus.", Response::HTTP_NOT_FOUND);
            }

            if ($avant->getColonne()->getProjet()->getId() !== $projet->getId()
                || $avant->getColonne()->getId() !== $cible->getId()) {
                // Le point d'insertion doit être une carte de la colonne cible.
                return $echec('Position invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        try {
            $tacheService->deplacer($tache, $cible, $avant);
        } catch (\InvalidArgumentException) {
            return $echec('Colonne invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($this->estModeFormulaire($request)) {
            $this->addFlash('success', 'Tâche déplacée.');

            return $this->redirectToRoute('app_kanban_projet', $paramsRoute);
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Déplacement d'une colonne (drop du drag-and-drop) : réponse courte
     * (statut + message) sur tous les cas, le JS en fait le rollback et le toast.
     */
    #[Route('/home/kanban/projet-{id}/colonne/{colonneId}/deplacer', name: 'app_kanban_colonne_deplacer', methods: ['POST'], requirements: ['id' => '\d+', 'colonneId' => '\d+'])]
    public function deplacerColonne(
        Request $request,
        Projet $projet,
        #[MapEntity(id: 'colonneId')]
        Colonne $colonne,
        ProjetService $projetService,
        TacheService $tacheService,
        ColonneRepository $colonneRepository,
    ): Response {
        $user = $this->requireUtilisateur();
        $paramsRoute = ['id' => $projet->getId()];
        $echec = fn (string $message, int $statut) => $this->jsonDeplacement($message, $statut, $request, 'app_kanban_projet', $paramsRoute);

        if (!$projetService->peutVoir($projet, $user)) {
            return $echec('Action non autorisée.', Response::HTTP_FORBIDDEN);
        }

        if ($projet->isArchive()) {
            return $echec('Projet archivé.', Response::HTTP_NOT_FOUND);
        }

        // La colonne déplacée doit être sur le board de ce projet.
        if ($colonne->getProjet()->getId() !== $projet->getId()) {
            return $echec('Colonne introuvable.', Response::HTTP_NOT_FOUND);
        }

        $form = $this->container->get('form.factory')
            ->createNamedBuilder('colonne_'.$colonne->getId().'_deplacer', FormType::class, null, ['csrf_field_name' => '_csrf_token', 'allow_extra_fields' => true])
            ->add('position', TextType::class)
            ->getForm();
        $form->handleRequest($request);

        if (!$form->isValid()) {
            $message = $this->estJetonInvalide($form) ? 'Requête invalide.' : 'Déplacement refusé.';

            return $echec($message, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $position = (string) $form->get('position')->getData();
        $avant = null;

        if ('fin' !== $position) {
            if (!ctype_digit($position)) {
                return $echec('Position invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $avant = $colonneRepository->find((int) $position);

            if (null === $avant) {
                return $echec("Cette colonne n'existe plus.", Response::HTTP_NOT_FOUND);
            }

            if ($avant->getProjet()->getId() !== $projet->getId()) {
                return $echec('Position invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        try {
            $tacheService->deplacerColonne($colonne, $avant);
        } catch (\InvalidArgumentException) {
            return $echec('Position invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($this->estModeFormulaire($request)) {
            $this->addFlash('success', 'Colonne déplacée.');

            return $this->redirectToRoute('app_kanban_projet', $paramsRoute);
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Réponse du déplacement : JSON sur le fetch (message non échappé pour
     * le toast), PRG + flash danger sur un formulaire classique (jamais de
     * refus silencieux).
     */
    private function jsonDeplacement(string $message, int $statut, ?Request $request = null, ?string $route = null, array $paramsRoute = []): Response
    {
        if (null !== $request && null !== $route && $this->estModeFormulaire($request)) {
            $this->addFlash('danger', $message);

            return $this->redirectToRoute($route, $paramsRoute);
        }

        return (new JsonResponse(['message' => $message], $statut))
            ->setEncodingOptions(JSON_UNESCAPED_UNICODE);
    }

    /**
     * Vrai si l'erreur racine vient du jeton (falsifié ou périmé) : le
     * toast affiche "Requête invalide." plutôt qu'un détail de champ.
     */
    private function estJetonInvalide(Form $form): bool
    {
        foreach ($form->getErrors(false) as $erreur) {
            if (in_array($erreur->getMessage(), self::JETONS_INVALIDES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Choix « Avant la tâche » : tâches de chaque colonne dans l'ordre
     * d'affichage, la tâche éditée exclue (on ne se place pas avant soi).
     *
     * @param array<int, list<Tache>> $tachesParColonne
     * @param array<int, Colonne> $colonnesParId
     */
    private function choixPositionTache(array $tachesParColonne, array $colonnesParId, ?int $idExclure): array
    {
        $choix = ['À la fin' => 'fin'];

        foreach ($colonnesParId as $idColonne => $colonne) {
            $sous = [];
            foreach ($tachesParColonne[$idColonne] ?? [] as $tache) {
                if ($tache->getId() === $idExclure) {
                    continue;
                }
                // Deux tâches au même titre ne doivent pas se neutraliser.
                $cle = $tache->getTitre();
                if (isset($sous[$cle])) {
                    $cle .= ' (' . $tache->getId() . ')';
                }
                $sous[$cle] = 'avant:' . $tache->getId();
            }
            if ([] === $sous) {
                continue;
            }
            // Deux colonnes au même nom ne doivent pas se neutraliser.
            $cle = $colonne->getNom();
            if (isset($choix[$cle])) {
                $cle .= ' (' . $idColonne . ')';
            }
            $choix[$cle] = $sous;
        }

        return $choix;
    }

    /**
     * Choix « Position » du formulaire de colonne: début, puis après/avant
     * chaque colonne dans l'ordre d'affichage, la colonne éditée exclue.
     *
     * @param array<int, Colonne> $elements
     */
    private function choixPositionColonne(array $elements, ?int $idExclu, string $libellDefaut, string $libellDebut): array
    {
        $choix = [
            $libellDefaut => $idExclu !== null ? 'ne-pas' : 'fin',
            $libellDebut => 'debut',
        ];

        foreach ($elements as $id => $element) {
            if ($id === $idExclu) {
                continue;
            }
            $cleApr = 'Après : ' . $element->getNom();
            if (isset($choix[$cleApr])) {
                $cleApr .= ' (' . $id . ')';
            }
            $cleAvant = 'Avant : ' . $element->getNom();
            if (isset($choix[$cleAvant])) {
                $cleAvant .= ' (' . $id . ')';
            }
            $choix[$cleApr] = 'apres:' . $id;
            $choix[$cleAvant] = 'avant:' . $id;
        }

        return $choix;
    }

    /**
     * Map le choix « Position » sur l'élément avant lequel insérer :
     * « debut » = premier, « apres:{id} » = élément suivant (fin si dernier).
     *
     * @param array<int, Colonne> $elements Ordre d'affichage, id en clés.
     *
     * @return array{ avant: ?int, invalide: bool }
     */
    private function resolutionPosition(string $position, array $elements): array
    {
        if ('' === $position || 'fin' === $position || 'ne-pas' === $position) {
            return ['avant' => null, 'invalide' => false];
        }

        if ('debut' === $position) {
            $id = array_key_first($elements);

            return null !== $id ? ['avant' => $id, 'invalide' => false] : ['avant' => null, 'invalide' => false];
        }

        if (preg_match('/^(avant|apres):(\d+)$/', $position, $m)) {
            $id = (int) $m[2];

            if (!isset($elements[$id])) {
                return ['avant' => null, 'invalide' => true];
            }

            if ('avant' === $m[1]) {
                return ['avant' => $id, 'invalide' => false];
            }

            $ids = array_keys($elements);
            $i = array_search($id, $ids, true);

            return ['avant' => $ids[$i + 1] ?? null, 'invalide' => false];
        }

        return ['avant' => null, 'invalide' => true];
    }

    /**
     * Le drag-and-drop passe par fetch (Sec-Fetch-Mode: cors); un formulaire
     * classique (Sec-Fetch-Mode: navigate) est répondu en PRG + flash.
     */
    private function estModeFormulaire(Request $request): bool
    {
        return 'navigate' === $request->headers->get('Sec-Fetch-Mode');
    }

    private function rendu(
        Request $request,
        ?Projet $projet,
        Utilisateur $user,
        TacheService $tacheService,
        ColonneRepository $colonneRepository,
        TacheRepository $tacheRepository,
        MembreProjetRepository $membreProjetRepository,
        SprintRepository $sprintRepository,
        string $route,
        array $paramsRoute,
    ): Response {
        if (null !== $projet) {
            $colonnes = $colonneRepository->findProjet($projet->getId());
            $colonnesParId = [];
            foreach ($colonnes as $colonne) {
                $colonnesParId[$colonne->getId()] = $colonne;
            }

            $taches = $tacheRepository->findProjet($projet->getId());

            // Regroupement des tâches par colonne (une requête, pas une par colonne).
            $tachesParColonne = [];
            foreach ($taches as $tache) {
                $tachesParColonne[$tache->getColonne()->getId()][] = $tache;
            }

            // Têtes des colonnes : libellé connu => classe et icône d'origine,
            // sinon classe kb-tag--slug neutre (slug du nom de colonne).
            // L'icône de la colonne prime sur le repli; le style inline porte
            // sa couleur (contraste lisible), vide si aucune (repli kb-tag--*).
            $colonnesTetes = [];
            foreach ($colonnes as $colonne) {
                $nomColonne = $colonne->getNom();

                if (isset(self::TETES[$nomColonne])) {
                    $tete = self::TETES[$nomColonne];
                } else {
                    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($nomColonne, 'UTF-8')) ?? '', '-');
                    $tete = ['kb-tag--' . ($slug ?: 'colonne'), 'bi-list'];
                }

                $icone = '' !== ($colonne->getIcone() ?? '') ? $colonne->getIcone() : $tete[1];

                $colonnesTetes[$colonne->getId()] = [$tete[0], $icone, $colonne->styleEntete()];
            }

            // Membres du projet, pour le sélecteur " responsable ": indexés
            // par id (libellé affiché via choice_label), deux membres au
            // même nom ne se neutralisent pas.
            $utilisateurs = [];
            foreach ($membreProjetRepository->findProjet($projet->getId()) as $membre) {
                $utilisateurs[$membre->getUtilisateur()->getId()] = $membre->getUtilisateur();
            }

            // Sprints par id (libellé affiché via choice_label): deux
            // sprints au même nom ne se neutralisent pas.
            $sprintsParId = [];
            foreach ($sprintRepository->findProjet($projet->getId(), Colonne::TYPE_FIN, Colonne::TYPE_EN_COURS) as $ligne) {
                $sprintsParId[$ligne['sprint']->getId()] = $ligne['sprint'];
            }

            $idsModifier = [];
            $idsSupprimer = [];
            foreach ($taches as $tache) {
                if ($tacheService->peutModifier($tache, $user)) {
                    $idsModifier[] = $tache->getId();
                }
                if ($tacheService->peutSupprimer($tache, $user)) {
                    $idsSupprimer[] = $tache->getId();
                }
            }

            $factory = $this->container->get('form.factory');

            // allow_extra_fields : un champ " action " falsifié est ignoré,
            // l'action vient de l'identité du formulaire soumis.
            $options = ['csrf_field_name' => '_csrf_token', 'allow_extra_fields' => true];

            // Une colonne en bout de board : nom requis, type par défaut
            // libre, couleur optionnelle, position choisie (défaut fin).
            $colonneCreer = $factory
                ->createNamedBuilder('colonne_creer', FormType::class, null, $options)
                ->add('nom', TextType::class, [
                    'label' => 'Nom',
                    'constraints' => [
                        new NotBlank(message: 'Saisissez le nom de la colonne.'),
                        new Length(max: 100, maxMessage: 'Le nom ne peut pas dépasser {{ limit }} caractères.'),
                    ],
                ])
                ->add('type', ChoiceType::class, ['label' => 'Type', 'choices' => $this->choixTypesColonne(), 'data' => Colonne::TYPE_LIBRE, 'invalid_message' => 'Sélectionnez un type de colonne.'])
                ->add('couleur', TextType::class, $this->optionsCouleur())
                ->add('icone', TextType::class, $this->optionsIcone())
                ->add('position', ChoiceType::class, ['label' => 'Position', 'data' => 'fin', 'invalid_message' => 'Position invalide.', 'choices' => $this->choixPositionColonne($colonnesParId, null, 'Fin du tableau', 'Début du tableau')])
                ->getForm();

            // Création de tâche : un formulaire par colonne, avec la colonne
            // présélectionnée (la modale de la colonne cible ce formulaire)
            // et le choix de la position (défaut fin de colonne).
            $choixPositionCreer = $this->choixPositionTache($tachesParColonne, $colonnesParId, null);
            $formsTacheCreer = [];
            foreach ($colonnes as $colonne) {
                $formsTacheCreer[$colonne->getId()] = $this->formulaireTacheCreer(
                    $factory,
                    'tache_creer_colonne_' . $colonne->getId(),
                    $options,
                    $utilisateurs,
                    $sprintsParId,
                    $colonnesParId,
                    null,
                    $colonne,
                    $choixPositionCreer,
                );
            }

            // Formulaires de toutes les tâches visibles : un POST forgé par un
            // non-ressortissant doit pouvoir être refusé (403), pas ignoré.
            // Le formulaire d'édition porte aussi le déplacement (colonne +
            // position) : la modale est réduite au déplacement pour les
            // membres sans droit d'édition, le serveur n'applique alors que
            // le déplacement.
            $forms = [];
            $tacheParId = [];
            foreach ($taches as $tache) {
                $id = $tache->getId();
                $tacheParId[$id] = $tache;

                // Le formulaire miroir la modale: sans droit d'edition,
                // seuls les champs de déplacement (colonne + position),
                // sinon tous les champs du DOM seraient effacés à la
                // soumission partielle (clearMissing du handler natif).
                $peutEditer = in_array($id, $idsModifier, true);
                $builder = $factory->createNamedBuilder('tache_' . $id . '_modifier', FormType::class, null, $options);

                if ($peutEditer) {
                    $builder
                        ->add('titre', TextType::class, ['data' => $tache->getTitre()] + $this->optionsTitre())
                        ->add('description', TextareaType::class, ['data' => $tache->getDescription(), 'required' => false])
                        ->add('priorite', ChoiceType::class, ['choices' => TacheService::PRIORITES, 'data' => $tache->getPriorite()])
                        ->add('dateEcheance', DateTimeType::class, $this->optionsEcheance($tache->getDateEcheance()))
                        ->add('responsable', ChoiceType::class, ['required' => false, 'placeholder' => 'Non assignée', 'choice_value' => 'id', 'choice_label' => static fn (Utilisateur $u): string => $u->getPrenom().' '.$u->getNom(), 'choices' => $utilisateurs, 'data' => $tache->getResponsable()])
                        ->add('sprint', ChoiceType::class, ['required' => false, 'placeholder' => 'Aucun sprint', 'choice_value' => 'id', 'choice_label' => 'nom', 'choices' => $sprintsParId, 'data' => $tache->getSprint()]);
                }

                $forms[$id]['modifier'] = $builder
                    ->add('colonne', ChoiceType::class, ['label' => 'Colonne', 'choice_value' => 'id', 'choice_label' => 'nom', 'choices' => $colonnesParId, 'data' => $tache->getColonne()])
                    ->add('position', ChoiceType::class, ['label' => 'Avant la tâche', 'data' => 'fin', 'invalid_message' => 'Position invalide.', 'choices' => $this->choixPositionTache($tachesParColonne, $colonnesParId, $id)])
                    ->getForm();

                $forms[$id]['supprimer'] = $factory
                    ->createNamedBuilder('tache_' . $id . '_supprimer', FormType::class, null, $options)
                    ->getForm();
            }

            // Actions de colonne (modifier, supprimer): un formulaire par
            // colonne, même garde que la création de colonne.
            $formsColonne = [];
            foreach ($colonnes as $colonne) {
                $idColonne = $colonne->getId();

                // Le sélecteur « Position » réutilise le contrat du
                // drag-and-drop (deplacerColonne) en mode formulaire.
                $formsColonne[$idColonne]['modifier'] = $factory
                    ->createNamedBuilder('colonne_' . $idColonne . '_modifier', FormType::class, null, $options)
                    ->add('nom', TextType::class, [
                        'label' => 'Nom',
                        'data' => $colonne->getNom(),
                        'constraints' => [
                            new NotBlank(message: 'Saisissez le nom de la colonne.'),
                            new Length(max: 100, maxMessage: 'Le nom ne peut pas dépasser {{ limit }} caractères.'),
                        ],
                    ])
                    ->add('type', ChoiceType::class, ['label' => 'Type', 'choices' => $this->choixTypesColonne(), 'data' => $colonne->getType(), 'invalid_message' => 'Sélectionnez un type de colonne.'])
                    ->add('couleur', TextType::class, ['data' => $colonne->getCouleur()] + $this->optionsCouleur())
                    ->add('icone', TextType::class, ['data' => $colonne->getIcone()] + $this->optionsIcone())
                    ->add('position', ChoiceType::class, ['label' => 'Position', 'data' => 'ne-pas', 'invalid_message' => 'Position invalide.', 'choices' => $this->choixPositionColonne($colonnesParId, $idColonne, 'Ne pas déplacer', 'Début du tableau')])
                    ->getForm();

                $formsColonne[$idColonne]['supprimer'] = $factory
                    ->createNamedBuilder('colonne_' . $idColonne . '_supprimer', FormType::class, null, $options)
                    ->getForm();
            }

            // POST périmé (objet supprimé depuis le rendu): pas de formulaire
            // correspondant, un avertissement évite l'échec silencieux.
            if ('POST' === $request->getMethod()) {
                foreach ($request->request->keys() as $cle) {
                    if (preg_match('/^tache_(\d+)_(?:modifier|supprimer)$/', $cle, $m) && !isset($tacheParId[(int) $m[1]])) {
                        $this->addFlash('warning', "Cette tâche n'existe plus.");

                        return $this->redirectToRoute($route, $paramsRoute);
                    }

                    if (preg_match('/^tache_creer_colonne_(\d+)$/', $cle, $m) && !isset($colonnesParId[(int) $m[1]])) {
                        $this->addFlash('warning', "Cette colonne n'existe plus.");

                        return $this->redirectToRoute($route, $paramsRoute);
                    }

                    if (preg_match('/^colonne_(\d+)_(?:modifier|supprimer)$/', $cle, $m) && !isset($colonnesParId[(int) $m[1]])) {
                        $this->addFlash('warning', "Cette colonne n'existe plus.");

                        return $this->redirectToRoute($route, $paramsRoute);
                    }
                }
            }

            // Refus d'action (403): la page courante est re-rendue avec le
            // toast d'erreur, le statut est conservé.
            try {
                $colonneCreer->handleRequest($request);
                foreach ($formsTacheCreer as $form) {
                    $form->handleRequest($request);
                }
                foreach ($forms as $formsLigne) {
                    foreach ($formsLigne as $form) {
                        $form->handleRequest($request);
                    }
                }
                foreach ($formsColonne as $formsLigne) {
                    foreach ($formsLigne as $form) {
                        $form->handleRequest($request);
                    }
                }

                if ($colonneCreer->isSubmitted()) {
                    if (!$colonneCreer->isValid()) {
                        $this->flashJetonInvalide($colonneCreer);

                        return $this->reRenduErreurs($this->vues($colonneCreer, $formsTacheCreer, $forms, $formsColonne), $projet, $colonnes, $colonnesTetes, $taches, $tachesParColonne, $utilisateurs, $idsModifier, $idsSupprimer, 'colonne-creer');
                    }

                    // Position résolue avant la création: un choix incohérent
                    // ne doit pas créer la colonne pour la refuser après.
                    $resolution = $this->resolutionPosition((string) $colonneCreer->get('position')->getData(), $colonnesParId);

                    if ($resolution['invalide']) {
                        $colonneCreer->get('position')->addError(new FormError('Position invalide.'));

                        return $this->reRenduErreurs($this->vues($colonneCreer, $formsTacheCreer, $forms, $formsColonne), $projet, $colonnes, $colonnesTetes, $taches, $tachesParColonne, $utilisateurs, $idsModifier, $idsSupprimer, 'colonne-creer');
                    }

                    $colonne = $tacheService->creerColonne(
                        $user,
                        $projet,
                        (string) $colonneCreer->get('nom')->getData(),
                        (string) $colonneCreer->get('type')->getData(),
                        $this->texteOuNull($colonneCreer->get('couleur')->getData()),
                        $this->texteOuNull($colonneCreer->get('icone')->getData()),
                    );

                    if (null !== $resolution['avant']) {
                        // Même chemin de persistance que le drag-and-drop.
                        $tacheService->deplacerColonne($colonne, $colonnesParId[$resolution['avant']]);

                        $this->addFlash('success', 'Colonne déplacée.');
                    }

                    $this->addFlash('success', sprintf('La colonne %s a été créée.', $colonne->getNom()));

                    return $this->redirectToRoute($route, $paramsRoute);
                }

                foreach ($formsTacheCreer as $idColonne => $form) {
                    if (!$form->isSubmitted()) {
                        continue;
                    }

                    if (!$form->isValid()) {
                        $this->flashJetonInvalide($form);

                        return $this->reRenduErreurs($this->vues($colonneCreer, $formsTacheCreer, $forms, $formsColonne), $projet, $colonnes, $colonnesTetes, $taches, $tachesParColonne, $utilisateurs, $idsModifier, $idsSupprimer, 'colonne-' . $idColonne . '-tache');
                    }

                    // Le formulaire est ancré sur sa colonne de modale : un POST
                    // amputé du champ colonne retombe sur cette colonne.
                    $colonneCible = $form->get('colonne')->getData() ?? $colonnesParId[(int) $idColonne];

                    // Position (défaut fin): résolue avant la création, le
                    // point d'insertion doit être une carte de la colonne
                    // cible, sinon la création est refusée en 422.
                    $positionSoumise = (string) $form->get('position')->getData();
                    $avant = null;

                    if ('' !== $positionSoumise && 'fin' !== $positionSoumise) {
                        if (!preg_match('/^avant:(\d+)$/', $positionSoumise, $m)
                            || !isset($tacheParId[(int) $m[1]])
                            || $tacheParId[(int) $m[1]]->getColonne()->getId() !== $colonneCible->getId()) {
                            $form->get('position')->addError(new FormError('Position invalide.'));

                            return $this->reRenduErreurs($this->vues($colonneCreer, $formsTacheCreer, $forms, $formsColonne), $projet, $colonnes, $colonnesTetes, $taches, $tachesParColonne, $utilisateurs, $idsModifier, $idsSupprimer, 'colonne-' . $idColonne . '-tache');
                        }

                        $avant = $tacheParId[(int) $m[1]];
                    }

                    $tache = $tacheService->creer(
                        $user,
                        (string) $form->get('titre')->getData(),
                        $this->texteOuNull($form->get('description')->getData()),
                        (string) $form->get('priorite')->getData(),
                        $form->get('dateEcheance')->getData(),
                        $form->get('responsable')->getData(),
                        $colonneCible,
                        $form->get('sprint')->getData(),
                    );

                    if (null !== $avant) {
                        // Même chemin de persistance que le drag-and-drop.
                        $tacheService->deplacer($tache, $colonneCible, $avant);
                    }

                    $this->addFlash('success', sprintf('La tâche %s a été créée.', $tache->getTitre()));

                    return $this->redirectToRoute($route, $paramsRoute);
                }

                foreach ($forms as $id => $formsLigne) {
                    foreach ($formsLigne as $type => $form) {
                        if (!$form->isSubmitted()) {
                            continue;
                        }

                        // Formes construites sur la liste du dessus : un POST
                        // périmé (tâche supprimée depuis le rendu) n'a pas de
                        // formulaire ici.
                        $tache = $tacheParId[$id];

                        // Autorisation avant toute validation : un POST non
                        // autorisé est refusé (403), quel que soit le jeton
                        // soumis. L'édition s'ouvre aux membres du projet
                        // (modale réduite: déplacement seul), le plein reste
                        // gardé par peutModifier.
                        if ('modifier' === $type) {
                            if (!$tacheService->peutCreer($projet, $user)) {
                                throw $this->createAccessDeniedException();
                            }
                        } elseif (!$tacheService->peutSupprimer($tache, $user)) {
                            throw $this->createAccessDeniedException();
                        }

                        if (!$form->isValid()) {
                            $this->flashJetonInvalide($form);

                            return $this->reRenduErreurs($this->vues($colonneCreer, $formsTacheCreer, $forms, $formsColonne), $projet, $colonnes, $colonnesTetes, $taches, $tachesParColonne, $utilisateurs, $idsModifier, $idsSupprimer, 'tache-' . $id . '-' . $type);
                        }

                        if ('supprimer' === $type) {
                            $titreAvant = $tache->getTitre();
                            $tacheService->supprimer($tache);

                            $this->addFlash('success', sprintf('La tâche %s a été supprimée.', $titreAvant));

                            return $this->redirectToRoute($route, $paramsRoute);
                        }

                        // Position du déplacement (défaut fin): le point
                        // d'insertion doit être une carte de la colonne
                        // cible, sinon la soumission est refusée en 422.
                        $cible = $form->get('colonne')->getData();
                        $positionSoumise = (string) $form->get('position')->getData();
                        $avant = null;

                        if ('' !== $positionSoumise && 'fin' !== $positionSoumise) {
                            if (!preg_match('/^avant:(\d+)$/', $positionSoumise, $m)
                                || !isset($tacheParId[(int) $m[1]])
                                || $tacheParId[(int) $m[1]]->getColonne()->getId() !== $cible->getId()) {
                                $form->get('position')->addError(new FormError('Position invalide.'));

                                return $this->reRenduErreurs($this->vues($colonneCreer, $formsTacheCreer, $forms, $formsColonne), $projet, $colonnes, $colonnesTetes, $taches, $tachesParColonne, $utilisateurs, $idsModifier, $idsSupprimer, 'tache-' . $id . '-' . $type);
                            }

                            $avant = $tacheParId[(int) $m[1]];
                        }

                        $titreAvant = $tache->getTitre();
                        $deplace = null !== $avant || $cible->getId() !== $tache->getColonne()->getId();
                        $peutEditer = $tacheService->peutModifier($tache, $user);

                        if ($peutEditer) {
                            // Modale pleine : champs d'édition + déplacement
                            // (un seul chemin de persistance, modifier).
                            $tacheService->modifier(
                                $tache,
                                (string) $form->get('titre')->getData(),
                                $this->texteOuNull($form->get('description')->getData()),
                                (string) $form->get('priorite')->getData(),
                                $form->get('dateEcheance')->getData(),
                                $form->get('responsable')->getData(),
                                $form->get('sprint')->getData(),
                                $cible,
                                $avant,
                            );
                        } elseif ($deplace) {
                            // Modale réduite (membre sans droit d'édition) :
                            // seul le déplacement est appliqué, les champs
                            // d'édition soumis sont ignorés.
                            $tacheService->deplacer($tache, $cible, $avant);
                        }

                        // Le flash de succès annonce ce qui a réellement été
                        // écrit : pas de "déplacée" pour un submit sans changement.
                        if ($peutEditer) {
                            $this->addFlash('success', sprintf('La tâche %s a été modifiée.', $titreAvant));

                            if ($deplace) {
                                $this->addFlash('success', 'Tâche déplacée.');
                            }
                        } elseif ($deplace) {
                            $this->addFlash('success', 'Tâche déplacée.');
                        }

                        return $this->redirectToRoute($route, $paramsRoute);
                    }
                }

                foreach ($formsColonne as $idColonne => $formsLigne) {
                    foreach ($formsLigne as $type => $form) {
                        if (!$form->isSubmitted()) {
                            continue;
                        }

                        // Même garde que la création de colonne: membre du
                        // projet ou admin global.
                        if (!$tacheService->peutCreer($projet, $user)) {
                            throw $this->createAccessDeniedException();
                        }

                        $colonne = $colonnesParId[$idColonne];
                        $nomAvant = $colonne->getNom();

                        if ('supprimer' === $type) {
                            if (!$form->isValid()) {
                                $this->flashJetonInvalide($form);

                                return $this->reRenduErreurs($this->vues($colonneCreer, $formsTacheCreer, $forms, $formsColonne), $projet, $colonnes, $colonnesTetes, $taches, $tachesParColonne, $utilisateurs, $idsModifier, $idsSupprimer, 'colonne-' . $idColonne . '-supprimer');
                            }

                            // FK tache.colonne NOT NULL RESTRICT: une colonne
                            // avec des tâches est refusée, pas d'orphelines.
                            $nbTaches = count($tachesParColonne[$idColonne] ?? []);

                            if (0 < $nbTaches) {
                                $form->addError(new FormError(sprintf('La colonne contient encore %d tâche%s : videz-la d\'abord.', $nbTaches, 1 < $nbTaches ? 's' : '')));

                                return $this->reRenduErreurs($this->vues($colonneCreer, $formsTacheCreer, $forms, $formsColonne), $projet, $colonnes, $colonnesTetes, $taches, $tachesParColonne, $utilisateurs, $idsModifier, $idsSupprimer, 'colonne-' . $idColonne . '-supprimer');
                            }

                            $tacheService->supprimerColonne($colonne);

                            $this->addFlash('success', sprintf('La colonne %s a été supprimée.', $nomAvant));

                            return $this->redirectToRoute($route, $paramsRoute);
                        }

                        if (!$form->isValid()) {
                            $this->flashJetonInvalide($form);

                            return $this->reRenduErreurs($this->vues($colonneCreer, $formsTacheCreer, $forms, $formsColonne), $projet, $colonnes, $colonnesTetes, $taches, $tachesParColonne, $utilisateurs, $idsModifier, $idsSupprimer, 'colonne-' . $idColonne . '-modifier');
                        }

                        // Position résolue avant la modification : un choix
                        // incohérent ne doit pas modifier la colonne.
                        $resolution = $this->resolutionPosition((string) $form->get('position')->getData(), $colonnesParId);

                        if ($resolution['invalide']) {
                            $form->get('position')->addError(new FormError('Position invalide.'));

                            return $this->reRenduErreurs($this->vues($colonneCreer, $formsTacheCreer, $forms, $formsColonne), $projet, $colonnes, $colonnesTetes, $taches, $tachesParColonne, $utilisateurs, $idsModifier, $idsSupprimer, 'colonne-' . $idColonne . '-modifier');
                        }

                        $tacheService->modifierColonne(
                            $colonne,
                            (string) $form->get('nom')->getData(),
                            (string) $form->get('type')->getData(),
                            $this->texteOuNull($form->get('couleur')->getData()),
                            $this->texteOuNull($form->get('icone')->getData()),
                        );

                        if (null !== $resolution['avant']) {
                            $tacheService->deplacerColonne($colonne, $colonnesParId[$resolution['avant']]);

                            $this->addFlash('success', 'Colonne déplacée.');
                        }

                        $this->addFlash('success', sprintf('La colonne %s a été modifiée.', $nomAvant));

                        return $this->redirectToRoute($route, $paramsRoute);
                    }
                }
            } catch (AccessDeniedException) {
                $this->addFlash('danger', 'Action non autorisée.');

                return $this->reRenduAccesRefuse($this->vues($colonneCreer, $formsTacheCreer, $forms, $formsColonne), $projet, $colonnes, $colonnesTetes, $taches, $tachesParColonne, $utilisateurs, $idsModifier, $idsSupprimer);
            }

            return $this->render('home/kanban.html.twig', [
                'projet' => $projet,
                'colonnes' => $colonnes,
                'colonnesTetes' => $colonnesTetes,
                'taches' => $taches,
                'tachesParColonne' => $tachesParColonne,
                'membres' => $utilisateurs,
                'peutModifier' => $idsModifier,
                'peutSupprimer' => $idsSupprimer,
                'forms' => $this->vues($colonneCreer, $formsTacheCreer, $forms, $formsColonne),
                'icones' => $this->iconesBootstrap(),
            ]);
        }

        // État vide : aucun projet actif, pas de projet-id dans l'URL.
        return $this->render('home/kanban.html.twig', [
            'projet' => null,
            'colonnes' => [],
            'colonnesTetes' => [],
            'taches' => [],
            'tachesParColonne' => [],
            'membres' => [],
            'peutModifier' => [],
            'peutSupprimer' => [],
            'forms' => [],
            'icones' => $this->iconesBootstrap(),
        ]);
    }

    /**
     * Premier projet actif du compte (admin : id minimal) : la même règle
     * que le dashboard par défaut.
     */
    private function premierProjetActif(ProjetRepository $projetRepository, Utilisateur $user): ?Projet
    {
        if (in_array(Utilisateur::ROLE_ADMIN, $user->getRoles(), true)) {
            return $projetRepository->createQueryBuilder('p')
                ->andWhere('p.archive = :archive')
                ->setParameter('archive', false)
                ->orderBy('p.id', \SortDirection::Ascending)
                ->setMaxResults(1)
                ->getQuery()
                ->getOneOrNullResult();
        }

        return $projetRepository->findPremierActifUtilisateur($user->getId());
    }

    /**
     * Formulaire de création d'une tâche, colonne et sprint présélectionnés
     * (modale de la colonne ou du sprint concerné).
     *
     * @param array<string, Utilisateur> $utilisateurs
     * @param array<int, \App\Entity\Sprint> $sprintsParId
     * @param array<int, Colonne> $colonnesParId
     */
    private function formulaireTacheCreer(
        FormFactoryInterface $factory,
        string $nomForm,
        array $options,
        array $utilisateurs,
        array $sprintsParId,
        array $colonnesParId,
        ?\App\Entity\Sprint $sprintDefaut,
        ?Colonne $colonneDefaut,
        array $choixPosition,
    ): Form {
        return $factory
            ->createNamedBuilder($nomForm, FormType::class, null, $options)
            ->add('titre', TextType::class, $this->optionsTitre())
            ->add('description', TextareaType::class, ['label' => 'Description', 'required' => false])
            ->add('priorite', ChoiceType::class, ['label' => 'Priorité', 'choices' => TacheService::PRIORITES, 'data' => 'normale'])
            ->add('dateEcheance', DateTimeType::class, $this->optionsEcheance())
            ->add('responsable', ChoiceType::class, ['label' => 'Responsable', 'required' => false, 'placeholder' => 'Non assignée', 'choice_value' => 'id', 'choice_label' => static fn (Utilisateur $u): string => $u->getPrenom().' '.$u->getNom(), 'choices' => $utilisateurs])
            ->add('sprint', ChoiceType::class, ['label' => 'Sprint', 'required' => false, 'placeholder' => 'Aucun sprint', 'choice_value' => 'id', 'choice_label' => 'nom', 'choices' => $sprintsParId, 'data' => $sprintDefaut])
            ->add('colonne', ChoiceType::class, ['label' => 'Colonne', 'choice_value' => 'id', 'choice_label' => 'nom', 'choices' => $colonnesParId, 'data' => $colonneDefaut])
            ->add('position', ChoiceType::class, ['label' => 'Avant la tâche', 'data' => 'fin', 'invalid_message' => 'Position invalide.', 'choices' => $choixPosition])
            ->getForm();
    }

    /**
     * @return array<string, mixed>
     */
    private function optionsEcheance(?\DateTimeInterface $data = null): array
    {
        return [
            'label' => 'Échéance',
            'required' => false,
            'input' => 'datetime_immutable',
            // html5 off : le format html5 interne contient les secondes,
            // inexploitables par l'input datetime-local du template.
            'html5' => false,
            // Pattern ICU du formateur : le T littéral s'écrit entre quotes
            // simples (un backslash tronquerait le pattern et l'heure
            // soumise serait parsée à minuit, sans erreur).
            'format' => "yyyy-MM-dd'T'HH:mm",
            'data' => $data,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function optionsCouleur(): array
    {
        return [
            'label' => 'Couleur',
            'required' => false,
            'constraints' => [
                new Length(max: 7, maxMessage: 'La couleur doit être au format #rrggbb.'),
                new Regex(pattern: '/^#[0-9a-fA-F]{6}$/', match: true, message: 'La couleur doit être au format #rrggbb.'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function optionsIcone(): array
    {
        return [
            'label' => 'Icône',
            'required' => false,
            'constraints' => [
                new Length(max: 50, maxMessage: 'Le nom d\'icône ne peut pas dépasser {{ limit }} caractères.'),
                new Regex(pattern: '/^bi-[A-Za-z0-9-]+$/', match: true, message: 'Le nom d\'icône doit commencer par bi- (ex. bi-check-lg).'),
            ],
        ];
    }

    /**
     * Icônes Bootstrap disponibles (assets/data/bootstrap-icons.json, source
     * unique de la liste, format nom => point de code), préfixées bi- et
     * triées dans l'ordre alphabétique. Lecture directe à chaque appel : le
     * fichier peut changer, et un cache statique stagnerait dans un
     * processus long (serveur de dev).
     *
     * @return list<string>
     */
    private function iconesBootstrap(): array
    {
        $chemin = $this->getParameter('kernel.project_dir') . '/assets/data/bootstrap-icons.json';

        if (!is_file($chemin) || false === ($contenu = file_get_contents($chemin))) {
            return [];
        }

        $brut = json_decode($contenu, true);

        if (!is_array($brut)) {
            return [];
        }

        // Les clés JSON ne sont pas supposées string: une clé numérique
        // n'est pas un nom d'icône, elle est ignorée.
        $noms = [];
        foreach (array_keys($brut) as $nom) {
            if (is_string($nom)) {
                $noms[] = 'bi-' . $nom;
            }
        }
        sort($noms);

        return $noms;
    }

    /**
     * @return array<string, mixed>
     */
    private function optionsTitre(): array
    {
        return [
            'label' => 'Titre',
            'constraints' => [
                new NotBlank(message: 'Saisissez le titre de la tâche.'),
                new Length(max: 200, maxMessage: 'Le titre ne peut pas dépasser {{ limit }} caractères.'),
            ],
        ];
    }

    /**
     * Types de colonne (sélecteur des modales) : la clé est le libellé
     * affiché, la valeur la valeur soumise (BDD).
     *
     * @return array<string, string>
     */
    private function choixTypesColonne(): array
    {
        return [
            'À faire' => Colonne::TYPE_A_FAIRE,
            'En cours' => Colonne::TYPE_EN_COURS,
            'Terminée' => Colonne::TYPE_FIN,
            'Aucune (libre)' => Colonne::TYPE_LIBRE,
        ];
    }

    /**
     * @param array<int, Form> $formsTacheCreer
     * @param array<int, array<string, Form>> $forms
     * @param array<int, array<string, Form>> $formsColonne
     *
     * @return array<int|string, mixed>
     */
    private function vues(Form $colonneCreer, array $formsTacheCreer, array $forms, array $formsColonne): array
    {
        $vues = [
            'colonneCreer' => $colonneCreer->createView(),
            'tacheCreer' => [],
            'colonne' => [],
        ];
        foreach ($formsTacheCreer as $idColonne => $form) {
            $vues['tacheCreer'][$idColonne] = $form->createView();
        }
        foreach ($formsColonne as $idColonne => $formsLigne) {
            foreach ($formsLigne as $type => $form) {
                $vues['colonne'][$idColonne][$type] = $form->createView();
            }
        }
        foreach ($forms as $id => $formsLigne) {
            foreach ($formsLigne as $type => $form) {
                $vues[$id][$type] = $form->createView();
            }
        }

        return $vues;
    }

    /**
     * Soumission invalide (champs ou jeton CSRF) : re-rendu des erreurs en 422,
     * Turbo ignore le corps d'une réponse 200 sans redirection.
     *
     * @param array<int|string, mixed> $vues
     * @param list<Colonne> $colonnes
     * @param array<int, array{0: string, 1: string, 2: string}> $colonnesTetes
     * @param list<\App\Entity\Tache> $taches
     * @param array<int, list<\App\Entity\Tache>> $tachesParColonne
     * @param array<string, Utilisateur> $utilisateurs
     * @param list<int> $idsModifier
     * @param list<int> $idsSupprimer
     */
    private function reRenduErreurs(array $vues, Projet $projet, array $colonnes, array $colonnesTetes, array $taches, array $tachesParColonne, array $utilisateurs, array $idsModifier, array $idsSupprimer, string $modalOuverte): Response
    {
        return $this->reRenduBoard($vues, $projet, $colonnes, $colonnesTetes, $taches, $tachesParColonne, $utilisateurs, $idsModifier, $idsSupprimer, $modalOuverte, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * Action refusée (403) : même re-rendu sans modale ouverte, le toast
     * flash porte l'information.
     *
     * @param array<int|string, mixed> $vues
     * @param list<Colonne> $colonnes
     * @param array<int, array{0: string, 1: string, 2: string}> $colonnesTetes
     * @param list<\App\Entity\Tache> $taches
     * @param array<int, list<\App\Entity\Tache>> $tachesParColonne
     * @param array<string, Utilisateur> $utilisateurs
     * @param list<int> $idsModifier
     * @param list<int> $idsSupprimer
     */
    private function reRenduAccesRefuse(array $vues, Projet $projet, array $colonnes, array $colonnesTetes, array $taches, array $tachesParColonne, array $utilisateurs, array $idsModifier, array $idsSupprimer): Response
    {
        return $this->reRenduBoard($vues, $projet, $colonnes, $colonnesTetes, $taches, $tachesParColonne, $utilisateurs, $idsModifier, $idsSupprimer, null, Response::HTTP_FORBIDDEN);
    }

    /**
     * @param array<int|string, mixed> $vues
     * @param list<Colonne> $colonnes
     * @param array<int, array{0: string, 1: string, 2: string}> $colonnesTetes
     * @param list<\App\Entity\Tache> $taches
     * @param array<int, list<\App\Entity\Tache>> $tachesParColonne
     * @param array<string, Utilisateur> $utilisateurs
     * @param list<int> $idsModifier
     * @param list<int> $idsSupprimer
     */
    private function reRenduBoard(array $vues, Projet $projet, array $colonnes, array $colonnesTetes, array $taches, array $tachesParColonne, array $utilisateurs, array $idsModifier, array $idsSupprimer, ?string $modalOuverte, int $statut): Response
    {
        $reponse = $this->render('home/kanban.html.twig', [
            'projet' => $projet,
            'colonnes' => $colonnes,
            'colonnesTetes' => $colonnesTetes,
            'taches' => $taches,
            'tachesParColonne' => $tachesParColonne,
            'membres' => $utilisateurs,
            'peutModifier' => $idsModifier,
            'peutSupprimer' => $idsSupprimer,
            'forms' => $vues,
            'icones' => $this->iconesBootstrap(),
            'modalOuverte' => $modalOuverte,
        ]);
        $reponse->setStatusCode($statut);

        return $reponse;
    }

    /**
     * Toast d'erreur si la soumission a échoué sur le jeton (falsifié ou
     * périmé): match sur le message d'erreur racine, les autres erreurs
     * racine ne doivent pas déclencher ce toast.
     */
    private function flashJetonInvalide(Form $form): void
    {
        foreach ($form->getErrors(false) as $erreur) {
            if (in_array($erreur->getMessage(), self::JETONS_INVALIDES, true)) {
                $this->addFlash('danger', 'Requête invalide.');

                return;
            }
        }
    }

    /**
     * Vide (ou espaces) vers null : les colonnes texte de la BDD sont NULL,
     * jamais de chaîne vide.
     */
    private function texteOuNull(mixed $valeur): ?string
    {
        $valeur = trim((string) $valeur);

        return '' === $valeur ? null : $valeur;
    }

    private function requireUtilisateur(): Utilisateur
    {
        $user = $this->getUser();

        if (!$user instanceof Utilisateur) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
