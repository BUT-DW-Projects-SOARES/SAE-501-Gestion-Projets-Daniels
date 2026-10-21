<?php

namespace App\Service\Board;

use App\Entity\Colonne;
use App\Entity\Projet;
use App\Entity\Sprint;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use App\Repository\ColonneRepository;
use App\Repository\MembreProjetRepository;
use App\Repository\SprintRepository;
use App\Repository\TacheRepository;
use App\Service\Projet\ProjetService;
use App\Service\Sprint\SprintService;
use App\Service\Tache\TacheService;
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
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Board sprints: chargement des données, assemblage des formulaires et
 * dispatch des soumissions; le contrôleur porte la réponse (flashes,
 * redirect PRG, re-rendu, rendu).
 */
final class SprintsBoardService
{
    public function __construct(
        private readonly ProjetService $projetService,
        private readonly SprintService $sprintService,
        private readonly TacheService $tacheService,
        private readonly SprintRepository $sprintRepository,
        private readonly TacheRepository $tacheRepository,
        private readonly ColonneRepository $colonneRepository,
        private readonly MembreProjetRepository $membreProjetRepository,
        private readonly FormFactoryInterface $factory,
    ) {
    }

    /**
     * Chargement du board (lignes sprints, compteurs, tâches, droits par
     * tâche) et assemblage des formulaires, un par modale affichée.
     */
    public function charger(Projet $projet, Utilisateur $user): SprintsBoard
    {
        $peutGerer = $this->projetService->peutGerer($projet, $user);

        $lignes = $this->sprintRepository->findProjet($projet->getId(), Colonne::TYPE_FIN, Colonne::TYPE_EN_COURS);

        $sprintsParId = [];
        // Compteurs projet (cartes en haut de page) déduits des dates Y-m-d (lexicographique = chronologique);
        // en retard = fin passée + au moins une tâche hors colonne "Terminés", exclusif de Terminé.
        $compteurs = ['total' => 0, 'aFaire' => 0, 'enCours' => 0, 'fait' => 0, 'enRetard' => 0];

        $aujourdhui = (new \DateTimeImmutable())->format('Y-m-d');
        foreach ($lignes as $ligne) {
            $sprint = $ligne['sprint'];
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

        // Tâches du projet regroupées par sprint pour les cartes du board (triées par ordre: le
        // drag-and-drop insère toujours en fin de sprint), orphelines dans leur groupe sans sprint.
        $tachesParSprint = [];
        $tachesSansSprint = [];
        $tachesListe = [];
        foreach ($this->tacheRepository->findProjet($projet->getId()) as $tache) {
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

        $colonnes = $this->colonneRepository->findProjet($projet->getId());
        $colonnesParId = [];
        foreach ($colonnes as $colonne) {
            $colonnesParId[$colonne->getId()] = $colonne;
        }
        $colonneDefaut = $colonnes[0] ?? null;

        // Sélecteur "responsable" des tâches: indexé par id, deux membres
        // au même nom ne se neutralisent pas.
        $utilisateurs = [];
        foreach ($this->membreProjetRepository->findProjet($projet->getId()) as $membre) {
            $utilisateurs[$membre->getUtilisateur()->getId()] = $membre->getUtilisateur();
        }

        // Droits par tâche affichée (édition: chef, admin, responsable;
        // suppression: chef, admin, créateur), mêmes gardes que le kanban.
        $idsModifier = [];
        $idsSupprimer = [];
        foreach ($tachesListe as $tache) {
            if ($this->tacheService->peutModifier($tache, $user)) {
                $idsModifier[] = $tache->getId();
            }
            if ($this->tacheService->peutSupprimer($tache, $user)) {
                $idsSupprimer[] = $tache->getId();
            }
        }

        // allow_extra_fields : un champ "action" falsifié est ignoré,
        // l'action vient de l'identité du formulaire soumis.
        $options = ['csrf_field_name' => '_csrf_token', 'allow_extra_fields' => true];

        // Tâches regroupées par colonne dans l'ordre d'affichage (findProjet),
        // pour les choix "Avant la tâche".
        $tachesParColonne = [];
        foreach ($tachesListe as $tache) {
            $tachesParColonne[$tache->getColonne()->getId()][] = $tache;
        }

        // Le sélecteur "Position" réutilise le contrat du drag-and-drop
        // (deplacer) en mode formulaire.
        $creer = $this->factory
            ->createNamedBuilder('sprint_creer', FormType::class, null, $options)
            ->add('nom', TextType::class, $this->optionsNom())
            ->add('objectif', TextareaType::class, ['label' => 'Objectif', 'required' => false])
            ->add('dateDebut', DateType::class, $this->optionsDate('Date de début', 'Saisissez la date de début.'))
            ->add('dateFin', DateType::class, $this->optionsDate('Date de fin', 'Saisissez la date de fin.'))
            ->add('position', ChoiceType::class, ['label' => 'Position', 'data' => 'fin', 'invalid_message' => 'Position invalide.', 'choices' => $this->choixPositionColonne($sprintsParId, null, 'Fin', 'Début')])
            ->getForm();

        // Formulaires de toutes les lignes visibles : un POST forgé doit
        // pouvoir être refusé (403), pas ignoré.
        $forms = [];
        $formsTacheCreer = [];
        foreach ($lignes as $ligne) {
            $sprint = $ligne['sprint'];
            $id = $sprint->getId();

            $forms[$id]['modifier'] = $this->factory
                ->createNamedBuilder('sprint_' . $id . '_modifier', FormType::class, null, $options)
                ->add('nom', TextType::class, ['data' => $sprint->getNom()] + $this->optionsNom())
                ->add('objectif', TextareaType::class, ['data' => $sprint->getObjectif(), 'required' => false])
                ->add('dateDebut', DateType::class, ['data' => $sprint->getDateDebut()] + $this->optionsDate('Date de début', 'Saisissez la date de début.'))
                ->add('dateFin', DateType::class, ['data' => $sprint->getDateFin()] + $this->optionsDate('Date de fin', 'Saisissez la date de fin.'))
                ->add('position', ChoiceType::class, ['label' => 'Position', 'data' => 'ne-pas', 'invalid_message' => 'Position invalide.', 'choices' => $this->choixPositionColonne($sprintsParId, $id, 'Ne pas déplacer', 'Début')])
                ->getForm();

            // Suppression sans perte : les tâches restent, orphelines.
            $forms[$id]['supprimer'] = $this->factory
                ->createNamedBuilder('sprint_' . $id . '_supprimer', FormType::class, null, $options)
                ->getForm();

            // Création d'une tâche dans le sprint (bouton +): sprint par
            // défaut "Sans sprint", colonne la première, position fin de colonne.
            $formsTacheCreer[$id] = $this->formulaireTacheCreer(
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

        // Actions de tâche (modifier, supprimer): un formulaire par tâche affichée, garde par tâche
        // (POST forgé refusé 403, pas ignoré); la colonne est présente car la page déplace entre colonnes.
        $formsTaches = [];
        foreach ($tachesListe as $tache) {
            $idTache = $tache->getId();

            // Le formulaire miroir la modale : sans droit d'édition, seuls
            // les champs de déplacement (sinon clearMissing efface le DOM).
            $peutEditer = in_array($idTache, $idsModifier, true);
            $builder = $this->factory->createNamedBuilder('tache_' . $idTache . '_modifier', FormType::class, null, $options);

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

            $formsTaches[$idTache]['supprimer'] = $this->factory
                ->createNamedBuilder('tache_' . $idTache . '_supprimer', FormType::class, null, $options)
                ->getForm();
        }

        return new SprintsBoard($projet, $lignes, $sprintsParId, $tachesParSprint, $tachesSansSprint, $tachesListe, $colonnesParId, $colonneDefaut, $utilisateurs, $idsModifier, $idsSupprimer, $compteurs, $peutGerer, $creer, $forms, $formsTacheCreer, $formsTaches);
    }

    /**
     * Dispatch des soumissions (stale-POST, CRUD sprints/tâches, refus
     * 403): renvoie le résultat, le contrôleur porte la réponse.
     */
    public function soumission(Request $request, SprintsBoard $board, Utilisateur $user): BoardSoumission
    {
        // POST périmé (sprint supprimé depuis le rendu): pas de formulaire
        // correspondant, un avertissement évite l'échec silencieux.
        if ('POST' === $request->getMethod()) {
            foreach ($request->request->keys() as $cle) {
                if (preg_match('/^sprint_(\d+)_(?:modifier|supprimer)$/', (string) $cle, $m) && !isset($board->sprintsParId[(int) $m[1]])) {
                    return BoardSoumission::ancien("Ce sprint n'existe plus.");
                }

                if (preg_match('/^tache_creer_sprint_(\d+)$/', (string) $cle, $m) && !isset($board->sprintsParId[(int) $m[1]])) {
                    return BoardSoumission::ancien("Ce sprint n'existe plus.");
                }

                if (preg_match('/^tache_(\d+)_(?:modifier|supprimer)$/', (string) $cle, $m) && !isset($board->tachesListe[(int) $m[1]])) {
                    return BoardSoumission::ancien("Cette tâche n'existe plus.");
                }
            }
        }

        // Refus d'action (403): la page courante est re-rendue avec le
        // toast d'erreur, le statut est conservé.
        try {
            $board->creer->handleRequest($request);
            foreach ($board->formsTacheCreer as $form) {
                $form->handleRequest($request);
            }
            foreach ($board->forms as $formsLigne) {
                foreach ($formsLigne as $form) {
                    $form->handleRequest($request);
                }
            }
            foreach ($board->formsTaches as $formsLigne) {
                foreach ($formsLigne as $form) {
                    $form->handleRequest($request);
                }
            }

            if ($board->creer->isSubmitted()) {
                // Actions sprint réservées au chef_projet ou à l'admin:
                // refus (403) avant toute validation.
                if (!$board->peutGerer) {
                    throw new AccessDeniedException('Action non autorisée.');
                }

                if (!$board->creer->isValid() || !$this->datesCoherentes($board->creer)) {
                    return BoardSoumission::erreurs($board->creer, 'sprint-creer');
                }

                // Position résolue avant la création: un choix incohérent
                // ne doit pas créer le sprint pour le refuser après.
                $resolution = $this->resolutionPosition((string) $board->creer->get('position')->getData(), $board->sprintsParId);

                if ($resolution['invalide']) {
                    $board->creer->get('position')->addError(new FormError('Position invalide.'));

                    return BoardSoumission::erreurs($board->creer, 'sprint-creer');
                }

                $sprint = $this->sprintService->creer(
                    $board->projet,
                    (string) $board->creer->get('nom')->getData(),
                    Texte::ouNull($board->creer->get('objectif')->getData()),
                    $board->creer->get('dateDebut')->getData(),
                    $board->creer->get('dateFin')->getData(),
                );

                $messages = [];

                if (null !== $resolution['avant']) {
                    // Même chemin de persistance que le drag-and-drop.
                    $this->sprintService->deplacer($sprint, $board->sprintsParId[$resolution['avant']]);

                    $messages[] = 'Sprint déplacé.';
                }

                $messages[] = sprintf('Le sprint %s a été créé.', $sprint->getNom());

                return BoardSoumission::succes(...$messages);
            }

            foreach ($board->forms as $id => $formsLigne) {
                foreach ($formsLigne as $type => $form) {
                    if (!$form->isSubmitted()) {
                        continue;
                    }

                    // Formulaires construits sur la liste du dessus: un POST périmé
                    // (sprint supprimé depuis le rendu) n'a pas de formulaire.
                    $sprint = $board->sprintsParId[$id];

                    // Autorisation avant toute validation (chef ou admin).
                    if (!$this->projetService->peutGerer($board->projet, $user)) {
                        throw new AccessDeniedException('Action non autorisée.');
                    }

                    if (!$form->isValid() || !$this->datesCoherentes($form)) {
                        return BoardSoumission::erreurs($form, 'sprint-' . $id . '-' . $type);
                    }

                    $resolution = null;

                    if ('modifier' === $type) {
                        // Position résolue avant la modification : un choix
                        // incohérent ne doit pas modifier le sprint.
                        $resolution = $this->resolutionPosition((string) $form->get('position')->getData(), $board->sprintsParId);

                        if ($resolution['invalide']) {
                            $form->get('position')->addError(new FormError('Position invalide.'));

                            return BoardSoumission::erreurs($form, 'sprint-' . $id . '-' . $type);
                        }
                    }

                    $nomAvant = $sprint->getNom();
                    $orphelines = 0;

                    match ($type) {
                        'modifier' => $this->sprintService->modifier(
                            $sprint,
                            (string) $form->get('nom')->getData(),
                            Texte::ouNull($form->get('objectif')->getData()),
                            $form->get('dateDebut')->getData(),
                            $form->get('dateFin')->getData(),
                        ),
                        'supprimer' => $orphelines = $this->sprintService->supprimer($sprint),
                    };

                    $messages = [];

                    if ('modifier' === $type && null !== $resolution['avant']) {
                        // Position choisie : même contrat que le drag-and-drop.
                        $this->sprintService->deplacer($sprint, $board->sprintsParId[$resolution['avant']]);

                        $messages[] = 'Sprint déplacé.';
                    }

                    $messages[] = match ($type) {
                        'modifier' => sprintf('Le sprint %s a été modifié.', $nomAvant),
                        default => match ($orphelines) {
                            0 => sprintf('Le sprint %s a été supprimé.', $nomAvant),
                            1 => sprintf('Le sprint %s a été supprimé, 1 tâche reste orpheline.', $nomAvant),
                            default => sprintf('Le sprint %s a été supprimé, %d tâches restent orphelines.', $nomAvant, $orphelines),
                        },
                    };

                    return BoardSoumission::succes(...$messages);
                }
            }

            // Création de tâches (membres du projet ou admin, garde de la page).
            foreach ($board->formsTacheCreer as $idSprint => $form) {
                if (!$form->isSubmitted()) {
                    continue;
                }

                $colonneCible = $form->get('colonne')->getData() ?? $board->colonneDefaut;

                if (null === $colonneCible) {
                    // Projet sans colonne : impossible de placer la tâche.
                    $form->get('colonne')->addError(new FormError('Sélectionnez une colonne.'));
                }

                if (null === $colonneCible || !$form->isValid()) {
                    return BoardSoumission::erreurs($form, 'sprint-' . $idSprint . '-tache');
                }

                // Position (défaut fin) résolue avant la création: le point d'insertion doit être
                // une carte de la colonne cible, sinon la création est refusée en 422.
                $positionSoumise = (string) $form->get('position')->getData();
                $avant = null;

                if ('' !== $positionSoumise && 'fin' !== $positionSoumise) {
                    if (!preg_match('/^avant:(\d+)$/', $positionSoumise, $m)
                        || !isset($board->tachesListe[(int) $m[1]])
                        || $board->tachesListe[(int) $m[1]]->getColonne()->getId() !== $colonneCible->getId()) {
                        $form->get('position')->addError(new FormError('Position invalide.'));

                        return BoardSoumission::erreurs($form, 'sprint-' . $idSprint . '-tache');
                    }

                    $avant = $board->tachesListe[(int) $m[1]];
                }

                $tache = $this->tacheService->creer(
                    $user,
                    (string) $form->get('titre')->getData(),
                    Texte::ouNull($form->get('description')->getData()),
                    (string) $form->get('priorite')->getData(),
                    $form->get('dateEcheance')->getData(),
                    $form->get('responsable')->getData(),
                    $colonneCible,
                    $form->get('sprint')->getData(),
                );

                if (null !== $avant) {
                    // Même chemin de persistance que le drag-and-drop.
                    $this->tacheService->deplacer($tache, $colonneCible, $avant);
                }

                return BoardSoumission::succes(sprintf('La tâche %s a été créée.', $tache->getTitre()));
            }

            // Actions de tâche: mêmes gardes que le kanban, l'édition
            // s'ouvre aux membres du projet (modale réduite, déplacement seul).
            foreach ($board->formsTaches as $idTache => $formsLigne) {
                foreach ($formsLigne as $type => $form) {
                    if (!$form->isSubmitted()) {
                        continue;
                    }

                    $tache = $board->tachesListe[$idTache];

                    // Autorisation avant toute validation : un POST non
                    // autorisé est refusé (403), quel que soit le jeton soumis.
                    if ('modifier' === $type) {
                        if (!$this->tacheService->peutCreer($board->projet, $user)) {
                            throw new AccessDeniedException('Action non autorisée.');
                        }
                    } elseif (!$this->tacheService->peutSupprimer($tache, $user)) {
                        throw new AccessDeniedException('Action non autorisée.');
                    }

                    if (!$form->isValid()) {
                        return BoardSoumission::erreurs($form, 'tache-' . $idTache . '-' . $type);
                    }

                    if ('supprimer' === $type) {
                        $titreAvant = $tache->getTitre();
                        $this->tacheService->supprimer($tache);

                        return BoardSoumission::succes(sprintf('La tâche %s a été supprimée.', $titreAvant));
                    }

                    // Position du déplacement (défaut fin): le point d'insertion doit être une carte
                    // de la colonne cible, sinon la soumission est refusée en 422.
                    $cible = $form->get('colonne')->getData();
                    $positionSoumise = (string) $form->get('position')->getData();
                    $avant = null;

                    if ('' !== $positionSoumise && 'fin' !== $positionSoumise) {
                        if (!preg_match('/^avant:(\d+)$/', $positionSoumise, $m)
                            || !isset($board->tachesListe[(int) $m[1]])
                            || $board->tachesListe[(int) $m[1]]->getColonne()->getId() !== $cible->getId()) {
                            $form->get('position')->addError(new FormError('Position invalide.'));

                            return BoardSoumission::erreurs($form, 'tache-' . $idTache . '-' . $type);
                        }

                        $avant = $board->tachesListe[(int) $m[1]];
                    }

                    $titreAvant = $tache->getTitre();
                    $deplace = null !== $avant || $cible->getId() !== $tache->getColonne()->getId();
                    $sprintCible = $form->get('sprint')->getData();
                    $sprintChange = $sprintCible !== $tache->getSprint();
                    $peutEditer = $this->tacheService->peutModifier($tache, $user);

                    if ($peutEditer) {
                        // Modale pleine : champs d'édition + déplacement
                        // (un seul chemin de persistance, modifier).
                        $this->tacheService->modifier(
                            $tache,
                            (string) $form->get('titre')->getData(),
                            Texte::ouNull($form->get('description')->getData()),
                            (string) $form->get('priorite')->getData(),
                            $form->get('dateEcheance')->getData(),
                            $form->get('responsable')->getData(),
                            $sprintCible,
                            $cible,
                            $avant,
                        );
                    } else {
                        // Modale réduite (sans droit d'édition): le sprint d'abord puis le déplacement, pour que
                        // la position kanban reste la dernière écrite (ordre partagé).
                        if ($sprintChange) {
                            $this->tacheService->deplacerSprint($tache, $sprintCible);
                        }
                        if ($deplace) {
                            $this->tacheService->deplacer($tache, $cible, $avant);
                        }
                    }

                    // Le flash de succès annonce ce qui a réellement été
                    // écrit : pas de "déplacée" pour un submit sans changement.
                    $messages = [];

                    if ($peutEditer) {
                        $messages[] = sprintf('La tâche %s a été modifiée.', $titreAvant);

                        if ($deplace) {
                            $messages[] = 'Tâche déplacée.';
                        }
                    } elseif ($deplace || $sprintChange) {
                        $messages[] = 'Tâche déplacée.';
                    }

                    return BoardSoumission::succes(...$messages);
                }
            }
        } catch (AccessDeniedException) {
            return BoardSoumission::refus();
        }

        return BoardSoumission::aucune();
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

    /**
     * Choix "Avant la tâche" : tâches de chaque colonne dans l'ordre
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
     * Choix "Position" du formulaire de colonne ou de sprint : début,
     * puis après/avant chaque élément affiché, l'élément édité exclu.
     *
     * @param array<int, Colonne|Sprint> $elements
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
     * Map le choix "Position" sur l'élément avant lequel insérer :
     * "debut" = premier, "apres:{id}" = élément suivant (fin si dernier).
     *
     * @param array<int, Colonne|Sprint> $elements Ordre d'affichage, id en clés.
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
     * Formulaire de création d'une tâche, colonne et sprint présélectionnés
     * (modale de la colonne ou du sprint concerné). Les défauts sont
     * facultatifs (nullable) selon la modale appelante, ex. sprint "Sans
     * sprint" côté sprints.
     *
     * @param array<string, Utilisateur> $utilisateurs
     * @param array<int, Sprint> $sprintsParId
     * @param array<int, Colonne> $colonnesParId
     */
    private function formulaireTacheCreer(
        string $nomForm,
        array $options,
        array $utilisateurs,
        array $sprintsParId,
        array $colonnesParId,
        ?Sprint $sprintDefaut,
        ?Colonne $colonneDefaut,
        array $choixPosition,
    ): Form {
        return $this->factory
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
            // Pattern ICU : le T littéral s'écrit entre quotes simples, un
            // backslash tronquerait le pattern (heure parsée à minuit).
            'format' => "yyyy-MM-dd'T'HH:mm",
            'data' => $data,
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
}
