<?php

namespace App\Controller;

use App\Entity\Colonne;
use App\Entity\Projet;
use App\Entity\Sprint;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use App\Repository\ColonneRepository;
use App\Repository\MembreProjetRepository;
use App\Repository\ProjetRepository;
use App\Repository\SprintRepository;
use App\Repository\TacheRepository;
use App\Service\ProjetService;
use App\Service\SprintService;
use App\Service\TacheService;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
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

/**
 * Sprints (/home/sprints et /home/sprints/projet-{id}) : création,
 * modification et suppression gardées par le chef_projet ou l'admin,
 * déduites du formulaire soumis, plus la création, l'édition et la
 * suppression des tâches d'un sprint (gardes par tâche, comme le kanban).
 * Sans projet-id : redirection vers le premier projet actif.
 */
final class SprintsController extends AbstractController
{
    /**
     * Messages d'erreur racine du jeton invalide (listener CSRF de Symfony):
     * fr (locale de l'app) et en (message défaut si le catalogue manque).
     */
    private const JETONS_INVALIDES = [
        'Le jeton CSRF est invalide. Veuillez renvoyer le formulaire.',
        'The CSRF token is invalid. Please try to resubmit the form.',
    ];

    #[Route('/home/sprints', name: 'app_sprints')]
    public function index(
        Request $request,
        ProjetService $projetService,
        SprintService $sprintService,
        TacheService $tacheService,
        SprintRepository $sprintRepository,
        TacheRepository $tacheRepository,
        ColonneRepository $colonneRepository,
        MembreProjetRepository $membreProjetRepository,
        ProjetRepository $projetRepository,
    ): Response {
        $user = $this->requireUtilisateur();
        $projet = $this->premierProjetActif($projetRepository, $user);

        if (null !== $projet) {
            // L'URL doit refléter le projet affiché.
            return $this->redirectToRoute('app_sprints_projet', ['id' => $projet->getId()]);
        }

        return $this->rendu($request, $projet, $user, $projetService, $sprintService, $tacheService, $sprintRepository, $tacheRepository, $colonneRepository, $membreProjetRepository, 'app_sprints', []);
    }

    /**
     * Sprints du projet choisi : 403 si non-membre non-admin, 404 si projet
     * archivé ou inconnu.
     */
    #[Route('/home/sprints/projet-{id}', name: 'app_sprints_projet', requirements: ['id' => '\d+'])]
    public function projet(
        Request $request,
        Projet $projet,
        ProjetService $projetService,
        SprintService $sprintService,
        TacheService $tacheService,
        SprintRepository $sprintRepository,
        TacheRepository $tacheRepository,
        ColonneRepository $colonneRepository,
        MembreProjetRepository $membreProjetRepository,
    ): Response {
        $user = $this->requireUtilisateur();

        if (!$projetService->peutVoir($projet, $user)) {
            throw $this->createAccessDeniedException();
        }

        if ($projet->isArchive()) {
            throw $this->createNotFoundException();
        }

        return $this->rendu($request, $projet, $user, $projetService, $sprintService, $tacheService, $sprintRepository, $tacheRepository, $colonneRepository, $membreProjetRepository, 'app_sprints_projet', ['id' => $projet->getId()]);
    }

    /**
     * Déplacement d'un sprint (drop du drag-and-drop) : réponse courte
     * (statut + message) sur tous les cas, le JS en fait le rollback et le toast.
     */
    #[Route('/home/sprints/projet-{id}/sprint/{sprintId}/deplacer', name: 'app_sprints_sprint_deplacer', methods: ['POST'], requirements: ['id' => '\d+', 'sprintId' => '\d+'])]
    public function deplacerSprint(
        Request $request,
        Projet $projet,
        #[MapEntity(id: 'sprintId')]
        Sprint $sprint,
        ProjetService $projetService,
        SprintService $sprintService,
        SprintRepository $sprintRepository,
    ): Response {
        $user = $this->requireUtilisateur();
        $paramsRoute = ['id' => $projet->getId()];
        $echec = fn (string $message, int $statut) => $this->jsonDeplacement($message, $statut, $request, 'app_sprints_projet', $paramsRoute);

        if (!$projetService->peutGerer($projet, $user)) {
            return $echec('Action non autorisée.', Response::HTTP_FORBIDDEN);
        }

        if ($projet->isArchive()) {
            return $echec('Projet archivé.', Response::HTTP_NOT_FOUND);
        }

        // Le sprint déplacé doit être sur le board de ce projet.
        if ($sprint->getProjet()->getId() !== $projet->getId()) {
            return $echec('Sprint introuvable.', Response::HTTP_NOT_FOUND);
        }

        $form = $this->container->get('form.factory')
            ->createNamedBuilder('sprint_'.$sprint->getId().'_deplacer', FormType::class, null, ['csrf_field_name' => '_csrf_token', 'allow_extra_fields' => true])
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

            $avant = $sprintRepository->find((int) $position);

            if (null === $avant) {
                return $echec("Ce sprint n'existe plus.", Response::HTTP_NOT_FOUND);
            }

            if ($avant->getProjet()->getId() !== $projet->getId()) {
                return $echec('Position invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        try {
            $sprintService->deplacer($sprint, $avant);
        } catch (\InvalidArgumentException) {
            return $echec('Position invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($this->estModeFormulaire($request)) {
            $this->addFlash('success', 'Sprint déplacé.');

            return $this->redirectToRoute('app_sprints_projet', $paramsRoute);
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Déplacement d'une tâche entre sprints (drop du drag-and-drop) :
     * réponse courte (statut + message) sur tous les cas, "sans-sprint"
     * = tâche orpheline (sprint NULL).
     */
    #[Route('/home/sprints/projet-{id}/tache/{tacheId}/deplacer-sprint', name: 'app_sprints_tache_deplacer', methods: ['POST'], requirements: ['id' => '\d+', 'tacheId' => '\d+'])]
    public function deplacerTacheSprint(
        Request $request,
        Projet $projet,
        #[MapEntity(id: 'tacheId')]
        Tache $tache,
        ProjetService $projetService,
        TacheService $tacheService,
        SprintRepository $sprintRepository,
    ): Response {
        $user = $this->requireUtilisateur();
        $paramsRoute = ['id' => $projet->getId()];
        $echec = fn (string $message, int $statut) => $this->jsonDeplacement($message, $statut, $request, 'app_sprints_projet', $paramsRoute);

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
            ->createNamedBuilder('tache_'.$tache->getId().'_deplacer_sprint', FormType::class, null, ['csrf_field_name' => '_csrf_token', 'allow_extra_fields' => true])
            ->add('sprint', TextType::class)
            ->getForm();
        $form->handleRequest($request);

        if (!$form->isValid()) {
            $message = $this->estJetonInvalide($form) ? 'Requête invalide.' : 'Déplacement refusé.';

            return $echec($message, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $cible = null;
        $cibleSoumise = (string) $form->get('sprint')->getData();

        if ('sans-sprint' !== $cibleSoumise) {
            if (!ctype_digit($cibleSoumise)) {
                return $echec('Sprint invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $cible = $sprintRepository->find((int) $cibleSoumise);

            if (null === $cible) {
                return $echec("Ce sprint n'existe plus.", Response::HTTP_NOT_FOUND);
            }

            if ($cible->getProjet()->getId() !== $projet->getId()) {
                return $echec('Sprint invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        try {
            $tacheService->deplacerSprint($tache, $cible);
        } catch (\InvalidArgumentException) {
            return $echec('Sprint invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($this->estModeFormulaire($request)) {
            $this->addFlash('success', 'Tâche déplacée.');

            return $this->redirectToRoute('app_sprints_projet', $paramsRoute);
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
     * Choix « Position » du formulaire de colonne ou de sprint: début, puis
     * après/avant chaque élément dans l'ordre d'affichage, l'élément édité
     * exclu.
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
        ProjetService $projetService,
        SprintService $sprintService,
        TacheService $tacheService,
        SprintRepository $sprintRepository,
        TacheRepository $tacheRepository,
        ColonneRepository $colonneRepository,
        MembreProjetRepository $membreProjetRepository,
        string $route,
        array $paramsRoute,
    ): Response {
        $peutGerer = null !== $projet && $projetService->peutGerer($projet, $user);

        $lignes = [];
        $sprintParId = [];
        $tachesParSprint = [];
        $tachesSansSprint = [];
        $tachesListe = [];
        $colonnes = [];
        $colonnesParId = [];
        $utilisateurs = [];
        $sprintsParId = [];
        $idsModifier = [];
        $idsSupprimer = [];
        // Compteurs projet (cartes en haut de page): total + sprints par
        // statut, déduits des dates (Y-m-d : l'ordre lexicographique est
        // l'ordre chronologique). Fin passée + au moins une tâche hors
        // colonne "Terminés" = en retard, exclusif de Terminé.
        $compteurs = ['total' => 0, 'aFaire' => 0, 'enCours' => 0, 'fait' => 0, 'enRetard' => 0];

        if (null !== $projet) {
            $lignes = $sprintRepository->findProjet($projet->getId(), Colonne::TYPE_FIN, Colonne::TYPE_EN_COURS);

            $aujourdhui = (new \DateTimeImmutable())->format('Y-m-d');
            foreach ($lignes as $ligne) {
                $sprint = $ligne['sprint'];
                $sprintParId[$sprint->getId()] = $sprint;
                // Indexé par id (libellé affiché via choice_label): deux
                // sprints au même nom ne se neutralisent pas.
                $sprintsParId[$sprint->getId()] = $sprint;
                $compteurs['total']++;

                if ($aujourdhui > $sprint->getDateFin()->format('Y-m-d')) {
                    if (0 < $ligne['enCours'] + $ligne['aFaire']) {
                        $compteurs['enRetard']++;
                    } else {
                        $compteurs['fait']++;
                    }
                } elseif ($aujourdhui < $sprint->getDateDebut()->format('Y-m-d')) {
                    $compteurs['aFaire']++;
                } else {
                    $compteurs['enCours']++;
                }
            }

            // Tâches du projet, regroupées par sprint pour les cartes du
            // board (triées par ordre du sprint: le drag-and-drop insere
            // toujours en fin de sprint), plus le groupe sans sprint
            // (orphelines) dans sa colonne dédiée. Toutes les tâches
            // affichées portent les actions d'édition et de suppression.
            foreach ($tacheRepository->findProjet($projet->getId()) as $tache) {
                if (null !== $tache->getSprint()) {
                    $tachesParSprint[$tache->getSprint()->getId()][] = $tache;
                } else {
                    $tachesSansSprint[] = $tache;
                }
                $tachesListe[$tache->getId()] = $tache;
            }
            $comparateurOrdre = static fn (Tache $a, Tache $b): int => [$a->getOrdre(), $a->getId()] <=> [$b->getOrdre(), $b->getId()];
            foreach ($tachesParSprint as &$tachesSprint) {
                usort($tachesSprint, $comparateurOrdre);
            }
            usort($tachesSansSprint, $comparateurOrdre);

            $colonnes = $colonneRepository->findProjet($projet->getId());
            foreach ($colonnes as $colonne) {
                $colonnesParId[$colonne->getId()] = $colonne;
            }

            // Membres du projet, pour le sélecteur " responsable " des tâches:
            // indexés par id (libellé affiché via choice_label), deux membres
            // au même nom ne se neutralisent pas.
            foreach ($membreProjetRepository->findProjet($projet->getId()) as $membre) {
                $utilisateurs[$membre->getUtilisateur()->getId()] = $membre->getUtilisateur();
            }

            // Tâches affichées: droits d'édition (chef, admin, responsable)
            // et de suppression (chef, admin, créateur), mêmes gardes que le
            // kanban.
            $idsModifier = [];
            $idsSupprimer = [];
            foreach ($tachesListe as $tache) {
                if ($tacheService->peutModifier($tache, $user)) {
                    $idsModifier[] = $tache->getId();
                }
                if ($tacheService->peutSupprimer($tache, $user)) {
                    $idsSupprimer[] = $tache->getId();
                }
            }

            // POST périmé (sprint supprimé depuis le rendu): pas de formulaire
            // correspondant, un avertissement évite l'échec silencieux.
            if ('POST' === $request->getMethod()) {
                foreach ($request->request->keys() as $cle) {
                    if (preg_match('/^sprint_(\d+)_(?:modifier|supprimer)$/', (string) $cle, $m) && !isset($sprintParId[(int) $m[1]])) {
                        $this->addFlash('warning', "Ce sprint n'existe plus.");

                        return $this->redirectToRoute($route, $paramsRoute);
                    }

                    if (preg_match('/^tache_creer_sprint_(\d+)$/', (string) $cle, $m) && !isset($sprintParId[(int) $m[1]])) {
                        $this->addFlash('warning', "Ce sprint n'existe plus.");

                        return $this->redirectToRoute($route, $paramsRoute);
                    }

                    if (preg_match('/^tache_(\d+)_(?:modifier|supprimer)$/', (string) $cle, $m) && !isset($tachesListe[(int) $m[1]])) {
                        $this->addFlash('warning', "Cette tâche n'existe plus.");

                        return $this->redirectToRoute($route, $paramsRoute);
                    }
                }
            }
        }

        $factory = $this->container->get('form.factory');

        // allow_extra_fields : un champ " action " falsifié est ignoré,
        // l'action vient de l'identité du formulaire soumis.
        $options = ['csrf_field_name' => '_csrf_token', 'allow_extra_fields' => true];

        $forms = [];
        $formsTacheCreer = [];
        $formsTaches = [];
        $colonneDefaut = $colonnes[0] ?? null;

        // Tâches regroupées par colonne dans l'ordre d'affichage (findProjet),
        // pour les choix « Avant la tâche ».
        $tachesParColonne = [];
        foreach ($tachesListe as $tache) {
            $tachesParColonne[$tache->getColonne()->getId()][] = $tache;
        }

        if (null !== $projet) {
            // Le sélecteur « Position » réutilise le contrat du drag-and-drop
            // (deplacer) en mode formulaire.
            $creer = $factory
                ->createNamedBuilder('sprint_creer', FormType::class, null, $options)
                ->add('nom', TextType::class, $this->optionsNom())
                ->add('objectif', TextareaType::class, ['label' => 'Objectif', 'required' => false])
                ->add('dateDebut', DateType::class, $this->optionsDate('Date de début', 'Saisissez la date de début.'))
                ->add('dateFin', DateType::class, $this->optionsDate('Date de fin', 'Saisissez la date de fin.'))
                ->add('position', ChoiceType::class, ['label' => 'Position', 'data' => 'fin', 'invalid_message' => 'Position invalide.', 'choices' => $this->choixPositionColonne($sprintsParId, null, 'Fin', 'Début')])
                ->getForm();

            // Formulaires de toutes les lignes visibles : un POST forgé doit
            // pouvoir être refusé (403), pas ignoré.
            foreach ($lignes as $ligne) {
                $sprint = $ligne['sprint'];
                $id = $sprint->getId();

                $forms[$id]['modifier'] = $factory
                    ->createNamedBuilder('sprint_' . $id . '_modifier', FormType::class, null, $options)
                    ->add('nom', TextType::class, ['data' => $sprint->getNom()] + $this->optionsNom())
                    ->add('objectif', TextareaType::class, ['data' => $sprint->getObjectif(), 'required' => false])
                    ->add('dateDebut', DateType::class, ['data' => $sprint->getDateDebut()] + $this->optionsDate('Date de début', 'Saisissez la date de début.'))
                    ->add('dateFin', DateType::class, ['data' => $sprint->getDateFin()] + $this->optionsDate('Date de fin', 'Saisissez la date de fin.'))
                    ->add('position', ChoiceType::class, ['label' => 'Position', 'data' => 'ne-pas', 'invalid_message' => 'Position invalide.', 'choices' => $this->choixPositionColonne($sprintsParId, $id, 'Ne pas déplacer', 'Début')])
                    ->getForm();

                // Suppression sans perte : les tâches restent, orphelines.
                $forms[$id]['supprimer'] = $factory
                    ->createNamedBuilder('sprint_' . $id . '_supprimer', FormType::class, null, $options)
                    ->getForm();

                // Création d'une tâche dans le sprint (bouton + de la colonne) :
                // sprint par défaut "Sans sprint", colonne par défaut la
                // première, position par défaut fin de colonne.
                $formsTacheCreer[$id] = $this->formulaireTacheCreer(
                    $factory,
                    'tache_creer_sprint_' . $id,
                    $options,
                    $utilisateurs,
                    $sprintsParId,
                    $colonnesParId,
                    null,
                    $colonneDefaut,
                    $this->choixPositionTache($tachesParColonne, $colonnesParId, null),
                );
            }

            // Actions de tâche (modifier, supprimer): un formulaire par tâche
            // affichée, garde par tâche comme le kanban (un POST forgé par un
            // non-ressortissant doit pouvoir être refusé 403, pas ignoré).
            // Le sélecteur de colonne est présent (obligatoire): la page
            // sprints peut déplacer la tâche d'une colonne à l'autre.
            $formsTaches = [];
            foreach ($tachesListe as $tache) {
                $idTache = $tache->getId();

                // Le formulaire miroir la modale: sans droit d'édition,
                // seuls les champs de déplacement (sprint, colonne,
                // position), sinon tous les champs du DOM seraient effacés
                // à la soumission partielle (clearMissing du handler natif).
                $peutEditer = in_array($idTache, $idsModifier, true);
                $builder = $factory->createNamedBuilder('tache_' . $idTache . '_modifier', FormType::class, null, $options);

                if ($peutEditer) {
                    $builder
                        ->add('titre', TextType::class, ['data' => $tache->getTitre()] + $this->optionsTitre())
                        ->add('description', TextareaType::class, ['data' => $tache->getDescription(), 'required' => false])
                        ->add('priorite', ChoiceType::class, ['choices' => TacheService::PRIORITES, 'data' => $tache->getPriorite()])
                        ->add('dateEcheance', DateTimeType::class, $this->optionsEcheance($tache->getDateEcheance()))
                        ->add('responsable', ChoiceType::class, ['required' => false, 'placeholder' => 'Non assignée', 'choice_value' => 'id', 'choice_label' => static fn (Utilisateur $u): string => $u->getPrenom().' '.$u->getNom(), 'choices' => $utilisateurs, 'data' => $tache->getResponsable()]);
                }

                $formsTaches[$idTache]['modifier'] = $builder
                    ->add('sprint', ChoiceType::class, ['required' => false, 'placeholder' => 'Aucun sprint', 'choice_value' => 'id', 'choice_label' => 'nom', 'choices' => $sprintsParId, 'data' => $tache->getSprint()])
                    ->add('colonne', ChoiceType::class, ['label' => 'Colonne', 'choice_value' => 'id', 'choice_label' => 'nom', 'choices' => $colonnesParId, 'data' => $tache->getColonne()])
                    ->add('position', ChoiceType::class, ['label' => 'Avant la tâche', 'data' => 'fin', 'invalid_message' => 'Position invalide.', 'choices' => $this->choixPositionTache($tachesParColonne, $colonnesParId, $idTache)])
                    ->getForm();

                $formsTaches[$idTache]['supprimer'] = $factory
                    ->createNamedBuilder('tache_' . $idTache . '_supprimer', FormType::class, null, $options)
                    ->getForm();
            }

            // Refus d'action (403): la page courante est re-rendue avec le
            // toast d'erreur, le statut est conservé.
            try {
                $creer->handleRequest($request);
                foreach ($formsTacheCreer as $form) {
                    $form->handleRequest($request);
                }
                foreach ($forms as $formsLigne) {
                    foreach ($formsLigne as $form) {
                        $form->handleRequest($request);
                    }
                }
                foreach ($formsTaches as $formsLigne) {
                    foreach ($formsLigne as $form) {
                        $form->handleRequest($request);
                    }
                }

                if ($creer->isSubmitted()) {
                    // Actions sprint réservées au chef_projet ou à l'admin:
                    // refus (403) avant toute validation.
                    if (!$peutGerer) {
                        throw $this->createAccessDeniedException();
                    }

                    if (!$creer->isValid() || !$this->datesCoherentes($creer)) {
                        $this->flashJetonInvalide($creer);

                        return $this->reRenduErreurs($this->vues($creer, $formsTacheCreer, $forms, $formsTaches), $projet, $lignes, $tachesParSprint, $tachesSansSprint, $tachesListe, $compteurs, $utilisateurs, $peutGerer, $idsModifier, $idsSupprimer, 'sprint-creer');
                    }

                    // Position résolue avant la création: un choix incohérent
                    // ne doit pas créer le sprint pour le refuser après.
                    $resolution = $this->resolutionPosition((string) $creer->get('position')->getData(), $sprintsParId);

                    if ($resolution['invalide']) {
                        $creer->get('position')->addError(new FormError('Position invalide.'));

                        return $this->reRenduErreurs($this->vues($creer, $formsTacheCreer, $forms, $formsTaches), $projet, $lignes, $tachesParSprint, $tachesSansSprint, $tachesListe, $compteurs, $utilisateurs, $peutGerer, $idsModifier, $idsSupprimer, 'sprint-creer');
                    }

                    $sprint = $sprintService->creer(
                        $projet,
                        (string) $creer->get('nom')->getData(),
                        $this->texteOuNull($creer->get('objectif')->getData()),
                        $creer->get('dateDebut')->getData(),
                        $creer->get('dateFin')->getData(),
                    );

                    if (null !== $resolution['avant']) {
                        // Même chemin de persistance que le drag-and-drop.
                        $sprintService->deplacer($sprint, $sprintsParId[$resolution['avant']]);

                        $this->addFlash('success', 'Sprint déplacé.');
                    }

                    $this->addFlash('success', sprintf('Le sprint %s a été créé.', $sprint->getNom()));

                    return $this->redirectToRoute($route, $paramsRoute);
                }

                foreach ($forms as $id => $formsLigne) {
                    foreach ($formsLigne as $type => $form) {
                        if (!$form->isSubmitted()) {
                            continue;
                        }

                        // Formes construites sur la liste du dessus : un POST
                        // périmé (sprint supprimé depuis le rendu) n'a pas de
                        // formulaire ici.
                        $sprint = $sprintParId[$id];

                        // Autorisation avant toute validation (chef ou admin).
                        if (!$projetService->peutGerer($projet, $user)) {
                            throw $this->createAccessDeniedException();
                        }

                        if (!$form->isValid() || !$this->datesCoherentes($form)) {
                            $this->flashJetonInvalide($form);

                            return $this->reRenduErreurs($this->vues($creer, $formsTacheCreer, $forms, $formsTaches), $projet, $lignes, $tachesParSprint, $tachesSansSprint, $tachesListe, $compteurs, $utilisateurs, $peutGerer, $idsModifier, $idsSupprimer, 'sprint-' . $id . '-' . $type);
                        }

                        if ('modifier' === $type) {
                            // Position résolue avant la modification : un choix
                            // incohérent ne doit pas modifier le sprint.
                            $resolution = $this->resolutionPosition((string) $form->get('position')->getData(), $sprintsParId);

                            if ($resolution['invalide']) {
                                $form->get('position')->addError(new FormError('Position invalide.'));

                                return $this->reRenduErreurs($this->vues($creer, $formsTacheCreer, $forms, $formsTaches), $projet, $lignes, $tachesParSprint, $tachesSansSprint, $tachesListe, $compteurs, $utilisateurs, $peutGerer, $idsModifier, $idsSupprimer, 'sprint-' . $id . '-' . $type);
                            }
                        }

                        $nomAvant = $sprint->getNom();
                        $orphelines = 0;

                        match ($type) {
                            'modifier' => $sprintService->modifier(
                                $sprint,
                                (string) $form->get('nom')->getData(),
                                $this->texteOuNull($form->get('objectif')->getData()),
                                $form->get('dateDebut')->getData(),
                                $form->get('dateFin')->getData(),
                            ),
                            'supprimer' => $orphelines = $sprintService->supprimer($sprint),
                        };

                        if ('modifier' === $type && null !== $resolution['avant']) {
                            // Position choisie : même contrat que le drag-and-drop.
                            $sprintService->deplacer($sprint, $sprintsParId[$resolution['avant']]);

                            $this->addFlash('success', 'Sprint déplacé.');
                        }

                        $this->addFlash('success', match ($type) {
                            'modifier' => sprintf('Le sprint %s a été modifié.', $nomAvant),
                            default => match ($orphelines) {
                                0 => sprintf('Le sprint %s a été supprimé.', $nomAvant),
                                1 => sprintf('Le sprint %s a été supprimé, 1 tâche reste orpheline.', $nomAvant),
                                default => sprintf('Le sprint %s a été supprimé, %d tâches restent orphelines.', $nomAvant, $orphelines),
                            },
                        });

                        return $this->redirectToRoute($route, $paramsRoute);
                    }
                }

                // Création de tâches (membres du projet ou admin, garde de la page).
                foreach ($formsTacheCreer as $idSprint => $form) {
                    if (!$form->isSubmitted()) {
                        continue;
                    }

                    $colonneCible = $form->get('colonne')->getData() ?? $colonneDefaut;

                    if (null === $colonneCible) {
                        // Projet sans colonne : impossible de placer la tâche.
                        $form->get('colonne')->addError(new FormError('Sélectionnez une colonne.'));
                    }

                    if (null === $colonneCible || !$form->isValid()) {
                        $this->flashJetonInvalide($form);

                        return $this->reRenduErreurs($this->vues($creer, $formsTacheCreer, $forms, $formsTaches), $projet, $lignes, $tachesParSprint, $tachesSansSprint, $tachesListe, $compteurs, $utilisateurs, $peutGerer, $idsModifier, $idsSupprimer, 'sprint-' . $idSprint . '-tache');
                    }

                    // Position (défaut fin): résolue avant la création, le
                    // point d'insertion doit être une carte de la colonne
                    // cible, sinon la création est refusée en 422.
                    $positionSoumise = (string) $form->get('position')->getData();
                    $avant = null;

                    if ('' !== $positionSoumise && 'fin' !== $positionSoumise) {
                        if (!preg_match('/^avant:(\d+)$/', $positionSoumise, $m)
                            || !isset($tachesListe[(int) $m[1]])
                            || $tachesListe[(int) $m[1]]->getColonne()->getId() !== $colonneCible->getId()) {
                            $form->get('position')->addError(new FormError('Position invalide.'));

                            return $this->reRenduErreurs($this->vues($creer, $formsTacheCreer, $forms, $formsTaches), $projet, $lignes, $tachesParSprint, $tachesSansSprint, $tachesListe, $compteurs, $utilisateurs, $peutGerer, $idsModifier, $idsSupprimer, 'sprint-' . $idSprint . '-tache');
                        }

                        $avant = $tachesListe[(int) $m[1]];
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

                // Actions de tâche (modifier, supprimer): mêmes gardes que le
                // kanban. L'édition s'ouvre aux membres du projet (modale
                // réduite: déplacement seul), le plein reste gardé par
                // peutModifier.
                foreach ($formsTaches as $idTache => $formsLigne) {
                    foreach ($formsLigne as $type => $form) {
                        if (!$form->isSubmitted()) {
                            continue;
                        }

                        $tache = $tachesListe[$idTache];

                        // Autorisation avant toute validation : un POST non
                        // autorisé est refusé (403), quel que soit le jeton
                        // soumis.
                        if ('modifier' === $type) {
                            if (!$tacheService->peutCreer($projet, $user)) {
                                throw $this->createAccessDeniedException();
                            }
                        } elseif (!$tacheService->peutSupprimer($tache, $user)) {
                            throw $this->createAccessDeniedException();
                        }

                        if (!$form->isValid()) {
                            $this->flashJetonInvalide($form);

                            return $this->reRenduErreurs($this->vues($creer, $formsTacheCreer, $forms, $formsTaches), $projet, $lignes, $tachesParSprint, $tachesSansSprint, $tachesListe, $compteurs, $utilisateurs, $peutGerer, $idsModifier, $idsSupprimer, 'tache-' . $idTache . '-' . $type);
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
                                || !isset($tachesListe[(int) $m[1]])
                                || $tachesListe[(int) $m[1]]->getColonne()->getId() !== $cible->getId()) {
                                $form->get('position')->addError(new FormError('Position invalide.'));

                                return $this->reRenduErreurs($this->vues($creer, $formsTacheCreer, $forms, $formsTaches), $projet, $lignes, $tachesParSprint, $tachesSansSprint, $tachesListe, $compteurs, $utilisateurs, $peutGerer, $idsModifier, $idsSupprimer, 'tache-' . $idTache . '-' . $type);
                            }

                            $avant = $tachesListe[(int) $m[1]];
                        }

                        $titreAvant = $tache->getTitre();
                        $deplace = null !== $avant || $cible->getId() !== $tache->getColonne()->getId();
                        $sprintCible = $form->get('sprint')->getData();
                        $sprintChange = $sprintCible !== $tache->getSprint();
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
                                $sprintCible,
                                $cible,
                                $avant,
                            );
                        } else {
                            // Modale réduite (membre sans droit d'édition) :
                            // seuls le déplacement et le sprint sont
                            // appliqués, les champs d'édition soumis sont
                            // ignorés. Le sprint d'abord : l'ordre est
                            // partagé (kanban et sprint), la position kanban
                            // choisie par l'utilisateur doit rester la
                            // dernière écrite.
                            if ($sprintChange) {
                                $tacheService->deplacerSprint($tache, $sprintCible);
                            }
                            if ($deplace) {
                                $tacheService->deplacer($tache, $cible, $avant);
                            }
                        }

                        // Le flash de succès annonce ce qui a réellement été
                        // écrit : pas de "déplacée" pour un submit sans changement.
                        if ($peutEditer) {
                            $this->addFlash('success', sprintf('La tâche %s a été modifiée.', $titreAvant));

                            if ($deplace) {
                                $this->addFlash('success', 'Tâche déplacée.');
                            }
                        } elseif ($deplace || $sprintChange) {
                            $this->addFlash('success', 'Tâche déplacée.');
                        }

                        return $this->redirectToRoute($route, $paramsRoute);
                    }
                }
            } catch (AccessDeniedException) {
                $this->addFlash('danger', 'Action non autorisée.');

                return $this->reRenduAccesRefuse($this->vues($creer, $formsTacheCreer, $forms, $formsTaches), $projet, $lignes, $tachesParSprint, $tachesSansSprint, $tachesListe, $compteurs, $utilisateurs, $peutGerer, $idsModifier, $idsSupprimer);
            }
        }

        return $this->render('home/sprints.html.twig', [
            'projet' => $projet,
            'lignes' => $lignes,
            'tachesParSprint' => $tachesParSprint,
            'tachesSansSprint' => $tachesSansSprint,
            'taches' => null !== $projet ? array_values($tachesListe) : [],
            'compteurs' => $compteurs,
            'membres' => $utilisateurs,
            'peutGerer' => $peutGerer,
            'peutModifier' => $idsModifier,
            'peutSupprimer' => $idsSupprimer,
            'forms' => null !== $projet ? $this->vues($creer, $formsTacheCreer, $forms, $formsTaches) : [],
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
     * Formulaire de création d'une tâche, colonne présélectionnée, sprint
     * par défaut "Sans sprint" (modale de la colonne du board concernée).
     *
     * @param array<string, Utilisateur> $utilisateurs
     * @param array<int, Sprint> $sprintsParId
     * @param array<int, Colonne> $colonnesParId
     */
    private function formulaireTacheCreer(
        FormFactoryInterface $factory,
        string $nomForm,
        array $options,
        array $utilisateurs,
        array $sprintsParId,
        array $colonnesParId,
        ?Sprint $sprintDefaut,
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
     * @param Form $creer
     * @param array<int, Form> $formsTacheCreer
     * @param array<int, array<string, Form>> $forms
     * @param array<int, array<string, Form>> $formsTaches
     *
     * @return array<int|string, mixed>
     */
    private function vues(Form $creer, array $formsTacheCreer, array $forms, array $formsTaches): array
    {
        $vues = [
            'creer' => $creer->createView(),
            'tacheCreer' => [],
            'tache' => [],
        ];
        foreach ($formsTacheCreer as $idSprint => $form) {
            $vues['tacheCreer'][$idSprint] = $form->createView();
        }
        foreach ($formsTaches as $idTache => $formsLigne) {
            foreach ($formsLigne as $type => $form) {
                $vues['tache'][$idTache][$type] = $form->createView();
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
     * @param list<array{ 'sprint': Sprint, 'terminees': int, 'enCours': int, 'aFaire': int }> $lignes
     * @param array<int, list<\App\Entity\Tache>> $tachesParSprint
     * @param list<\App\Entity\Tache> $tachesSansSprint
     * @param array<string, int> $compteurs
     * @param array<string, Utilisateur> $utilisateurs
     * @param list<int> $idsModifier
     * @param list<int> $idsSupprimer
     */
    private function reRenduErreurs(array $vues, ?Projet $projet, array $lignes, array $tachesParSprint, array $tachesSansSprint, array $tachesListe, array $compteurs, array $utilisateurs, bool $peutGerer, array $idsModifier, array $idsSupprimer, string $modalOuverte): Response
    {
        return $this->reRenduBoard($vues, $projet, $lignes, $tachesParSprint, $tachesSansSprint, $tachesListe, $compteurs, $utilisateurs, $peutGerer, $idsModifier, $idsSupprimer, $modalOuverte, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * Action refusée (403) : même re-rendu sans modale ouverte, le toast
     * flash porte l'information.
     *
     * @param array<int|string, mixed> $vues
     * @param list<array{ 'sprint': Sprint, 'terminees': int, 'enCours': int, 'aFaire': int }> $lignes
     * @param array<int, list<\App\Entity\Tache>> $tachesParSprint
     * @param list<\App\Entity\Tache> $tachesSansSprint
     * @param array<string, int> $compteurs
     * @param array<string, Utilisateur> $utilisateurs
     * @param list<int> $idsModifier
     * @param list<int> $idsSupprimer
     */
    private function reRenduAccesRefuse(array $vues, ?Projet $projet, array $lignes, array $tachesParSprint, array $tachesSansSprint, array $tachesListe, array $compteurs, array $utilisateurs, bool $peutGerer, array $idsModifier, array $idsSupprimer): Response
    {
        return $this->reRenduBoard($vues, $projet, $lignes, $tachesParSprint, $tachesSansSprint, $tachesListe, $compteurs, $utilisateurs, $peutGerer, $idsModifier, $idsSupprimer, null, Response::HTTP_FORBIDDEN);
    }

    /**
     * @param array<int|string, mixed> $vues
     * @param list<array{ 'sprint': Sprint, 'terminees': int, 'enCours': int, 'aFaire': int }> $lignes
     * @param array<int, list<\App\Entity\Tache>> $tachesParSprint
     * @param list<\App\Entity\Tache> $tachesSansSprint
     * @param array<string, int> $compteurs
     * @param array<string, Utilisateur> $utilisateurs
     * @param list<int> $idsModifier
     * @param list<int> $idsSupprimer
     */
    private function reRenduBoard(array $vues, ?Projet $projet, array $lignes, array $tachesParSprint, array $tachesSansSprint, array $tachesListe, array $compteurs, array $utilisateurs, bool $peutGerer, array $idsModifier, array $idsSupprimer, ?string $modalOuverte, int $statut): Response
    {
        $reponse = $this->render('home/sprints.html.twig', [
            'projet' => $projet,
            'lignes' => $lignes,
            'tachesParSprint' => $tachesParSprint,
            'tachesSansSprint' => $tachesSansSprint,
            'taches' => array_values($tachesListe),
            'compteurs' => $compteurs,
            'membres' => $utilisateurs,
            'peutGerer' => $peutGerer,
            'peutModifier' => $idsModifier,
            'peutSupprimer' => $idsSupprimer,
            'forms' => $vues,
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

    /**
     * @return array<string, mixed>
     */
    private function optionsNom(): array
    {
        return [
            'label' => 'Nom',
            'constraints' => [
                new NotBlank(message: 'Saisissez le nom du sprint.'),
                new Length(max: 150, maxMessage: 'Le nom ne peut pas dépasser {{ limit }} caractères.'),
            ],
        ];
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
     * Les colonnes date_debut / date_fin sont DATE (date_immutable) et
     * requises : le formulaire doit produire des DateTimeImmutable.
     *
     * @return array<string, mixed>
     */
    private function optionsDate(string $label, string $messageVide): array
    {
        return [
            'label' => $label,
            'input' => 'datetime_immutable',
            // Format HTML5 des input date: lisible et indépendant du locale.
            'format' => 'yyyy-MM-dd',
            'constraints' => [new NotBlank(message: $messageVide)],
        ];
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
     * Contrôle inter-champs (une contrainte ne voit qu'un seul champ) : début
     * postérieur à la fin, erreur lisible re-rendue en 422.
     */
    private function datesCoherentes(Form $form): bool
    {
        if (!$form->has('dateDebut') || !$form->has('dateFin')) {
            return true;
        }

        $debut = $form->get('dateDebut')->getData();
        $fin = $form->get('dateFin')->getData();

        if (null !== $debut && null !== $fin && $debut > $fin) {
            $form->addError(new FormError('La date de fin doit être postérieure ou égale à la date de début.'));

            return false;
        }

        return true;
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
