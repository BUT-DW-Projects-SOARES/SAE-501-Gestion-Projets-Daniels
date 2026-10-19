<?php

namespace App\Controller;

use App\Entity\Colonne;
use App\Entity\Projet;
use App\Entity\Utilisateur;
use App\Repository\ColonneRepository;
use App\Repository\MembreProjetRepository;
use App\Repository\ProjetRepository;
use App\Repository\SprintRepository;
use App\Repository\TacheRepository;
use App\Service\AdminDashboardService;
use App\Service\ProjetService;
use App\Service\TacheService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Form;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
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
 * l'admin, édition et suppression gardées par tâche. Sans projet-id :
 * redirection vers le premier projet actif.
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
            foreach ($sprintRepository->findProjet($projet->getId(), AdminDashboardService::COLONNE_TERMINEES, AdminDashboardService::COLONNE_EN_COURS) as $ligne) {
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

            // Une colonne en bout de board : nom requis, couleur optionnelle,
            // ordre en fin de projet.
            $colonneCreer = $factory
                ->createNamedBuilder('colonne_creer', FormType::class, null, $options)
                ->add('nom', TextType::class, [
                    'label' => 'Nom',
                    'constraints' => [
                        new NotBlank(message: 'Saisissez le nom de la colonne.'),
                        new Length(max: 100, maxMessage: 'Le nom ne peut pas dépasser {{ limit }} caractères.'),
                    ],
                ])
                ->add('couleur', TextType::class, $this->optionsCouleur())
                ->add('icone', TextType::class, $this->optionsIcone())
                ->getForm();

            // Création de tâche : un formulaire par colonne, avec la colonne
            // présélectionnée (la modale de la colonne cible ce formulaire).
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
                );
            }

            // Formulaires de toutes les tâches visibles : un POST forgé par un
            // non-ressortissant doit pouvoir être refusé (403), pas ignoré.
            $forms = [];
            $tacheParId = [];
            foreach ($taches as $tache) {
                $id = $tache->getId();
                $tacheParId[$id] = $tache;

                $forms[$id]['modifier'] = $factory
                    ->createNamedBuilder('tache_' . $id . '_modifier', FormType::class, null, $options)
                    ->add('titre', TextType::class, ['data' => $tache->getTitre()] + $this->optionsTitre())
                    ->add('description', TextareaType::class, ['data' => $tache->getDescription(), 'required' => false])
                    ->add('priorite', ChoiceType::class, ['choices' => TacheService::PRIORITES, 'data' => $tache->getPriorite()])
                    ->add('dateEcheance', DateTimeType::class, $this->optionsEcheance($tache->getDateEcheance()))
                    ->add('responsable', ChoiceType::class, ['required' => false, 'placeholder' => 'Non assignée', 'choice_value' => 'id', 'choice_label' => static fn (Utilisateur $u): string => $u->getPrenom().' '.$u->getNom(), 'choices' => $utilisateurs, 'data' => $tache->getResponsable()])
                    ->add('sprint', ChoiceType::class, ['required' => false, 'placeholder' => 'Aucun sprint', 'choice_value' => 'id', 'choice_label' => 'nom', 'choices' => $sprintsParId, 'data' => $tache->getSprint()])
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
                    ->add('couleur', TextType::class, ['data' => $colonne->getCouleur()] + $this->optionsCouleur())
                    ->add('icone', TextType::class, ['data' => $colonne->getIcone()] + $this->optionsIcone())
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

                    $colonne = $tacheService->creerColonne(
                        $user,
                        $projet,
                        (string) $colonneCreer->get('nom')->getData(),
                        $this->texteOuNull($colonneCreer->get('couleur')->getData()),
                        $this->texteOuNull($colonneCreer->get('icone')->getData()),
                    );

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
                        // autorisé est refusé (403), quel que soit le jeton soumis.
                        $autorise = 'modifier' === $type
                            ? $tacheService->peutModifier($tache, $user)
                            : $tacheService->peutSupprimer($tache, $user);

                        if (!$autorise) {
                            throw $this->createAccessDeniedException();
                        }

                        if (!$form->isValid()) {
                            $this->flashJetonInvalide($form);

                            return $this->reRenduErreurs($this->vues($colonneCreer, $formsTacheCreer, $forms, $formsColonne), $projet, $colonnes, $colonnesTetes, $taches, $tachesParColonne, $utilisateurs, $idsModifier, $idsSupprimer, 'tache-' . $id . '-' . $type);
                        }

                        $titreAvant = $tache->getTitre();

                        match ($type) {
                            'modifier' => $tacheService->modifier(
                                $tache,
                                (string) $form->get('titre')->getData(),
                                $this->texteOuNull($form->get('description')->getData()),
                                (string) $form->get('priorite')->getData(),
                                $form->get('dateEcheance')->getData(),
                                $form->get('responsable')->getData(),
                                $form->get('sprint')->getData(),
                            ),
                            'supprimer' => $tacheService->supprimer($tache),
                        };

                        $this->addFlash('success', match ($type) {
                            'modifier' => sprintf('La tâche %s a été modifiée.', $titreAvant),
                            default => sprintf('La tâche %s a été supprimée.', $titreAvant),
                        });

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

                        $tacheService->modifierColonne(
                            $colonne,
                            (string) $form->get('nom')->getData(),
                            $this->texteOuNull($form->get('couleur')->getData()),
                            $this->texteOuNull($form->get('icone')->getData()),
                        );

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
