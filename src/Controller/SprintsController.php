<?php

namespace App\Controller;

use App\Entity\Colonne;
use App\Entity\Projet;
use App\Entity\Sprint;
use App\Entity\Utilisateur;
use App\Repository\ColonneRepository;
use App\Repository\MembreProjetRepository;
use App\Repository\ProjetRepository;
use App\Repository\SprintRepository;
use App\Repository\TacheRepository;
use App\Service\AdminDashboardService;
use App\Service\ProjetService;
use App\Service\SprintService;
use App\Service\TacheService;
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
            $lignes = $sprintRepository->findProjet($projet->getId(), AdminDashboardService::COLONNE_TERMINEES, AdminDashboardService::COLONNE_EN_COURS);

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

            // Tâches du projet, regroupées par sprint pour les cartes des
            // colonnes du board. Les seules affichées (celles avec un
            // sprint) portent les actions d'édition et de suppression.
            foreach ($tacheRepository->findProjet($projet->getId()) as $tache) {
                if (null !== $tache->getSprint()) {
                    $tachesParSprint[$tache->getSprint()->getId()][] = $tache;
                    $tachesListe[$tache->getId()] = $tache;
                }
            }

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

        if (null !== $projet) {
            $creer = $factory
                ->createNamedBuilder('sprint_creer', FormType::class, null, $options)
                ->add('nom', TextType::class, $this->optionsNom())
                ->add('objectif', TextareaType::class, ['label' => 'Objectif', 'required' => false])
                ->add('dateDebut', DateType::class, $this->optionsDate('Date de début', 'Saisissez la date de début.'))
                ->add('dateFin', DateType::class, $this->optionsDate('Date de fin', 'Saisissez la date de fin.'))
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
                    ->getForm();

                // Suppression sans perte : les tâches restent, orphelines.
                $forms[$id]['supprimer'] = $factory
                    ->createNamedBuilder('sprint_' . $id . '_supprimer', FormType::class, null, $options)
                    ->getForm();

                // Création d'une tâche dans le sprint (bouton + de la colonne) :
                // sprint présélectionné, colonne par défaut la première.
                $formsTacheCreer[$id] = $this->formulaireTacheCreer(
                    $factory,
                    'tache_creer_sprint_' . $id,
                    $options,
                    $utilisateurs,
                    $sprintsParId,
                    $colonnesParId,
                    $sprint,
                    $colonneDefaut,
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

                $formsTaches[$idTache]['modifier'] = $factory
                    ->createNamedBuilder('tache_' . $idTache . '_modifier', FormType::class, null, $options)
                    ->add('titre', TextType::class, ['data' => $tache->getTitre()] + $this->optionsTitre())
                    ->add('description', TextareaType::class, ['data' => $tache->getDescription(), 'required' => false])
                    ->add('priorite', ChoiceType::class, ['choices' => TacheService::PRIORITES, 'data' => $tache->getPriorite()])
                    ->add('dateEcheance', DateTimeType::class, $this->optionsEcheance($tache->getDateEcheance()))
                    ->add('responsable', ChoiceType::class, ['required' => false, 'placeholder' => 'Non assignée', 'choice_value' => 'id', 'choice_label' => static fn (Utilisateur $u): string => $u->getPrenom().' '.$u->getNom(), 'choices' => $utilisateurs, 'data' => $tache->getResponsable()])
                    ->add('sprint', ChoiceType::class, ['required' => false, 'placeholder' => 'Aucun sprint', 'choice_value' => 'id', 'choice_label' => 'nom', 'choices' => $sprintsParId, 'data' => $tache->getSprint()])
                    ->add('colonne', ChoiceType::class, ['label' => 'Colonne', 'choice_value' => 'id', 'choice_label' => 'nom', 'choices' => $colonnesParId, 'data' => $tache->getColonne()])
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

                        return $this->reRenduErreurs($this->vues($creer, $formsTacheCreer, $forms, $formsTaches), $projet, $lignes, $tachesParSprint, $tachesListe, $compteurs, $utilisateurs, $peutGerer, $idsModifier, $idsSupprimer, 'sprint-creer');
                    }

                    $sprint = $sprintService->creer(
                        $projet,
                        (string) $creer->get('nom')->getData(),
                        $this->texteOuNull($creer->get('objectif')->getData()),
                        $creer->get('dateDebut')->getData(),
                        $creer->get('dateFin')->getData(),
                    );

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

                            return $this->reRenduErreurs($this->vues($creer, $formsTacheCreer, $forms, $formsTaches), $projet, $lignes, $tachesParSprint, $tachesListe, $compteurs, $utilisateurs, $peutGerer, $idsModifier, $idsSupprimer, 'sprint-' . $id . '-' . $type);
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

                        return $this->reRenduErreurs($this->vues($creer, $formsTacheCreer, $forms, $formsTaches), $projet, $lignes, $tachesParSprint, $tachesListe, $compteurs, $utilisateurs, $peutGerer, $idsModifier, $idsSupprimer, 'sprint-' . $idSprint . '-tache');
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

                    $this->addFlash('success', sprintf('La tâche %s a été créée.', $tache->getTitre()));

                    return $this->redirectToRoute($route, $paramsRoute);
                }

                // Actions de tâche (modifier, supprimer): mêmes gardes que le
                // kanban, édition par responsable, suppression par créateur.
                foreach ($formsTaches as $idTache => $formsLigne) {
                    foreach ($formsLigne as $type => $form) {
                        if (!$form->isSubmitted()) {
                            continue;
                        }

                        $tache = $tachesListe[$idTache];

                        // Autorisation avant toute validation : un POST non
                        // autorisé est refusé (403), quel que soit le jeton
                        // soumis.
                        $autorise = 'modifier' === $type
                            ? $tacheService->peutModifier($tache, $user)
                            : $tacheService->peutSupprimer($tache, $user);

                        if (!$autorise) {
                            throw $this->createAccessDeniedException();
                        }

                        if (!$form->isValid()) {
                            $this->flashJetonInvalide($form);

                            return $this->reRenduErreurs($this->vues($creer, $formsTacheCreer, $forms, $formsTaches), $projet, $lignes, $tachesParSprint, $tachesListe, $compteurs, $utilisateurs, $peutGerer, $idsModifier, $idsSupprimer, 'tache-' . $idTache . '-' . $type);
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
                                $form->get('colonne')->getData(),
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
            } catch (AccessDeniedException) {
                $this->addFlash('danger', 'Action non autorisée.');

                return $this->reRenduAccesRefuse($this->vues($creer, $formsTacheCreer, $forms, $formsTaches), $projet, $lignes, $tachesParSprint, $tachesListe, $compteurs, $utilisateurs, $peutGerer, $idsModifier, $idsSupprimer);
            }
        }

        return $this->render('home/sprints.html.twig', [
            'projet' => $projet,
            'lignes' => $lignes,
            'tachesParSprint' => $tachesParSprint,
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
     * Formulaire de création d'une tâche, sprint et colonne présélectionnés
     * (modale de la colonne du board concernée).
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
        Sprint $sprintDefaut,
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
     * @param array<string, int> $compteurs
     * @param array<string, Utilisateur> $utilisateurs
     * @param list<int> $idsModifier
     * @param list<int> $idsSupprimer
     */
    private function reRenduErreurs(array $vues, ?Projet $projet, array $lignes, array $tachesParSprint, array $tachesListe, array $compteurs, array $utilisateurs, bool $peutGerer, array $idsModifier, array $idsSupprimer, string $modalOuverte): Response
    {
        return $this->reRenduBoard($vues, $projet, $lignes, $tachesParSprint, $tachesListe, $compteurs, $utilisateurs, $peutGerer, $idsModifier, $idsSupprimer, $modalOuverte, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * Action refusée (403) : même re-rendu sans modale ouverte, le toast
     * flash porte l'information.
     *
     * @param array<int|string, mixed> $vues
     * @param list<array{ 'sprint': Sprint, 'terminees': int, 'enCours': int, 'aFaire': int }> $lignes
     * @param array<int, list<\App\Entity\Tache>> $tachesParSprint
     * @param array<string, int> $compteurs
     * @param array<string, Utilisateur> $utilisateurs
     * @param list<int> $idsModifier
     * @param list<int> $idsSupprimer
     */
    private function reRenduAccesRefuse(array $vues, ?Projet $projet, array $lignes, array $tachesParSprint, array $tachesListe, array $compteurs, array $utilisateurs, bool $peutGerer, array $idsModifier, array $idsSupprimer): Response
    {
        return $this->reRenduBoard($vues, $projet, $lignes, $tachesParSprint, $tachesListe, $compteurs, $utilisateurs, $peutGerer, $idsModifier, $idsSupprimer, null, Response::HTTP_FORBIDDEN);
    }

    /**
     * @param array<int|string, mixed> $vues
     * @param list<array{ 'sprint': Sprint, 'terminees': int, 'enCours': int, 'aFaire': int }> $lignes
     * @param array<int, list<\App\Entity\Tache>> $tachesParSprint
     * @param array<string, int> $compteurs
     * @param array<string, Utilisateur> $utilisateurs
     * @param list<int> $idsModifier
     * @param list<int> $idsSupprimer
     */
    private function reRenduBoard(array $vues, ?Projet $projet, array $lignes, array $tachesParSprint, array $tachesListe, array $compteurs, array $utilisateurs, bool $peutGerer, array $idsModifier, array $idsSupprimer, ?string $modalOuverte, int $statut): Response
    {
        $reponse = $this->render('home/sprints.html.twig', [
            'projet' => $projet,
            'lignes' => $lignes,
            'tachesParSprint' => $tachesParSprint,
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
