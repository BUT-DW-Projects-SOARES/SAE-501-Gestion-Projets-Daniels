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
use App\Service\Tache\TacheService;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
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
use Symfony\Component\Validator\Constraints\Regex;

/**
 * Board kanban: chargement des données, assemblage des formulaires et
 * dispatch des soumissions; le contrôleur porte la réponse (flashes,
 * redirect PRG, re-rendu, rendu).
 */
final class KanbanBoardService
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

    public function __construct(
        private readonly TacheService $tacheService,
        private readonly ColonneRepository $colonneRepository,
        private readonly TacheRepository $tacheRepository,
        private readonly MembreProjetRepository $membreProjetRepository,
        private readonly SprintRepository $sprintRepository,
        private readonly FormFactoryInterface $factory,
    ) {
    }

    /**
     * Chargement du board (colonnes, tâches, droits par tâche) et
     * assemblage des formulaires, un par modale affichée.
     */
    public function charger(Projet $projet, Utilisateur $user): KanbanBoard
    {
        $colonnes = $this->colonneRepository->findProjet($projet->getId());
        $colonnesParId = [];
        foreach ($colonnes as $colonne) {
            $colonnesParId[$colonne->getId()] = $colonne;
        }

        $taches = $this->tacheRepository->findProjet($projet->getId());

        // Regroupement des tâches par colonne (une requête, pas une par colonne).
        $tachesParColonne = [];
        foreach ($taches as $tache) {
            $tachesParColonne[$tache->getColonne()->getId()][] = $tache;
        }

        // Têtes des colonnes: libellé connu => classe et icône d'origine, sinon neutres (slug du nom);
        // l'icône de la colonne prime, le style inline porte sa couleur, vide si aucune.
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

        // Sélecteur "responsable": indexé par id, deux membres au même
        // nom ne se neutralisent pas (libellé affiché via choice_label).
        $utilisateurs = [];
        foreach ($this->membreProjetRepository->findProjet($projet->getId()) as $membre) {
            $utilisateurs[$membre->getUtilisateur()->getId()] = $membre->getUtilisateur();
        }

        // Sprints par id (libellé affiché via choice_label): deux
        // sprints au même nom ne se neutralisent pas.
        $sprintsParId = [];
        foreach ($this->sprintRepository->findProjet($projet->getId(), Colonne::TYPE_FIN, Colonne::TYPE_EN_COURS) as $ligne) {
            $sprintsParId[$ligne['sprint']->getId()] = $ligne['sprint'];
        }

        $idsModifier = [];
        $idsSupprimer = [];
        foreach ($taches as $tache) {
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

        // Une colonne en bout de board : nom requis, type par défaut
        // libre, couleur optionnelle, position choisie (défaut fin).
        $colonneCreer = $this->factory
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

        // Création de tâche: un formulaire par colonne, colonne présélectionnée (la modale cible ce formulaire),
        // position par défaut fin de colonne.
        $choixPositionCreer = $this->choixPositionTache($tachesParColonne, $colonnesParId, null);
        $formsTacheCreer = [];
        foreach ($colonnes as $colonne) {
            $formsTacheCreer[$colonne->getId()] = $this->formulaireTacheCreer(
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

        // Formulaires de toutes les tâches visibles: un POST forgé par un non-ressortissant est refusé (403), pas ignoré;
        // sans droit d'édition, le formulaire ne porte que le déplacement.
        $forms = [];
        $tacheParId = [];
        foreach ($taches as $tache) {
            $id = $tache->getId();
            $tacheParId[$id] = $tache;

            // Le formulaire miroir la modale: sans droit d'édition, seuls les champs de déplacement (colonne + position),
            // sinon clearMissing effacerait le DOM à la soumission.
            $peutEditer = in_array($id, $idsModifier, true);
            $builder = $this->factory->createNamedBuilder('tache_' . $id . '_modifier', FormType::class, null, $options);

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

            $forms[$id]['supprimer'] = $this->factory
                ->createNamedBuilder('tache_' . $id . '_supprimer', FormType::class, null, $options)
                ->getForm();
        }

        // Actions de colonne (modifier, supprimer): un formulaire par
        // colonne, même garde que la création de colonne.
        $formsColonne = [];
        foreach ($colonnes as $colonne) {
            $idColonne = $colonne->getId();

            // Le sélecteur "Position" réutilise le contrat du
            // drag-and-drop (deplacerColonne) en mode formulaire.
            $formsColonne[$idColonne]['modifier'] = $this->factory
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

            $formsColonne[$idColonne]['supprimer'] = $this->factory
                ->createNamedBuilder('colonne_' . $idColonne . '_supprimer', FormType::class, null, $options)
                ->getForm();
        }

        return new KanbanBoard($projet, $colonnes, $colonnesParId, $colonnesTetes, $taches, $tachesParColonne, $tacheParId, $utilisateurs, $idsModifier, $idsSupprimer, $colonneCreer, $formsTacheCreer, $forms, $formsColonne);
    }

    /**
     * Dispatch des soumissions (stale-POST, CRUD tâches/colonnes, refus
     * 403): renvoie le résultat, le contrôleur porte la réponse.
     */
    public function soumission(Request $request, KanbanBoard $board, Utilisateur $user): BoardSoumission
    {
        // POST périmé (objet supprimé depuis le rendu): pas de formulaire
        // correspondant, un avertissement évite l'échec silencieux.
        if ('POST' === $request->getMethod()) {
            foreach ($request->request->keys() as $cle) {
                if (preg_match('/^tache_(\d+)_(?:modifier|supprimer)$/', $cle, $m) && !isset($board->tacheParId[(int) $m[1]])) {
                    return BoardSoumission::ancien("Cette tâche n'existe plus.");
                }

                if (preg_match('/^tache_creer_colonne_(\d+)$/', $cle, $m) && !isset($board->colonnesParId[(int) $m[1]])) {
                    return BoardSoumission::ancien("Cette colonne n'existe plus.");
                }

                if (preg_match('/^colonne_(\d+)_(?:modifier|supprimer)$/', $cle, $m) && !isset($board->colonnesParId[(int) $m[1]])) {
                    return BoardSoumission::ancien("Cette colonne n'existe plus.");
                }
            }
        }

        // Refus d'action (403): la page courante est re-rendue avec le
        // toast d'erreur, le statut est conservé.
        try {
            $board->colonneCreer->handleRequest($request);
            foreach ($board->formsTacheCreer as $form) {
                $form->handleRequest($request);
            }
            foreach ($board->forms as $formsLigne) {
                foreach ($formsLigne as $form) {
                    $form->handleRequest($request);
                }
            }
            foreach ($board->formsColonne as $formsLigne) {
                foreach ($formsLigne as $form) {
                    $form->handleRequest($request);
                }
            }

            if ($board->colonneCreer->isSubmitted()) {
                if (!$board->colonneCreer->isValid()) {
                    return BoardSoumission::erreurs($board->colonneCreer, 'colonne-creer');
                }

                // Position résolue avant la création: un choix incohérent
                // ne doit pas créer la colonne pour la refuser après.
                $resolution = $this->resolutionPosition((string) $board->colonneCreer->get('position')->getData(), $board->colonnesParId);

                if ($resolution['invalide']) {
                    $board->colonneCreer->get('position')->addError(new FormError('Position invalide.'));

                    return BoardSoumission::erreurs($board->colonneCreer, 'colonne-creer');
                }

                $colonne = $this->tacheService->creerColonne(
                    $user,
                    $board->projet,
                    (string) $board->colonneCreer->get('nom')->getData(),
                    (string) $board->colonneCreer->get('type')->getData(),
                    Texte::ouNull($board->colonneCreer->get('couleur')->getData()),
                    Texte::ouNull($board->colonneCreer->get('icone')->getData()),
                );

                $messages = [];

                if (null !== $resolution['avant']) {
                    // Même chemin de persistance que le drag-and-drop.
                    $this->tacheService->deplacerColonne($colonne, $board->colonnesParId[$resolution['avant']]);

                    $messages[] = 'Colonne déplacée.';
                }

                $messages[] = sprintf('La colonne %s a été créée.', $colonne->getNom());

                return BoardSoumission::succes(...$messages);
            }

            foreach ($board->formsTacheCreer as $idColonne => $form) {
                if (!$form->isSubmitted()) {
                    continue;
                }

                if (!$form->isValid()) {
                    return BoardSoumission::erreurs($form, 'colonne-' . $idColonne . '-tache');
                }

                // Le formulaire est ancré sur sa colonne de modale : un POST
                // amputé du champ colonne retombe sur cette colonne.
                $colonneCible = $form->get('colonne')->getData() ?? $board->colonnesParId[(int) $idColonne];

                // Position (défaut fin) résolue avant la création: le point d'insertion doit être
                // une carte de la colonne cible, sinon la création est refusée en 422.
                $positionSoumise = (string) $form->get('position')->getData();
                $avant = null;

                if ('' !== $positionSoumise && 'fin' !== $positionSoumise) {
                    if (!preg_match('/^avant:(\d+)$/', $positionSoumise, $m)
                        || !isset($board->tacheParId[(int) $m[1]])
                        || $board->tacheParId[(int) $m[1]]->getColonne()->getId() !== $colonneCible->getId()) {
                        $form->get('position')->addError(new FormError('Position invalide.'));

                        return BoardSoumission::erreurs($form, 'colonne-' . $idColonne . '-tache');
                    }

                    $avant = $board->tacheParId[(int) $m[1]];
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

            foreach ($board->forms as $id => $formsLigne) {
                foreach ($formsLigne as $type => $form) {
                    if (!$form->isSubmitted()) {
                        continue;
                    }

                    // Formulaires construits sur la liste du dessus: un POST périmé
                    // (tâche supprimée depuis le rendu) n'a pas de formulaire.
                    $tache = $board->tacheParId[$id];

                    // Autorisation avant toute validation: un POST non autorisé est refusé (403), quel que soit le jeton;
                    // sans droit d'édition, modale réduite au déplacement seul.
                    if ('modifier' === $type) {
                        if (!$this->tacheService->peutCreer($board->projet, $user)) {
                            throw new AccessDeniedException('Action non autorisée.');
                        }
                    } elseif (!$this->tacheService->peutSupprimer($tache, $user)) {
                        throw new AccessDeniedException('Action non autorisée.');
                    }

                    if (!$form->isValid()) {
                        return BoardSoumission::erreurs($form, 'tache-' . $id . '-' . $type);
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
                            || !isset($board->tacheParId[(int) $m[1]])
                            || $board->tacheParId[(int) $m[1]]->getColonne()->getId() !== $cible->getId()) {
                            $form->get('position')->addError(new FormError('Position invalide.'));

                            return BoardSoumission::erreurs($form, 'tache-' . $id . '-' . $type);
                        }

                        $avant = $board->tacheParId[(int) $m[1]];
                    }

                    $titreAvant = $tache->getTitre();
                    $deplace = null !== $avant || $cible->getId() !== $tache->getColonne()->getId();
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
                            $form->get('sprint')->getData(),
                            $cible,
                            $avant,
                        );
                    } elseif ($deplace) {
                        // Modale réduite (membre sans droit d'édition) :
                        // seul le déplacement s'applique, les champs d'édition soumis sont ignorés.
                        $this->tacheService->deplacer($tache, $cible, $avant);
                    }

                    // Le flash de succès annonce ce qui a réellement été
                    // écrit : pas de "déplacée" pour un submit sans changement.
                    $messages = [];

                    if ($peutEditer) {
                        $messages[] = sprintf('La tâche %s a été modifiée.', $titreAvant);

                        if ($deplace) {
                            $messages[] = 'Tâche déplacée.';
                        }
                    } elseif ($deplace) {
                        $messages[] = 'Tâche déplacée.';
                    }

                    return BoardSoumission::succes(...$messages);
                }
            }

            foreach ($board->formsColonne as $idColonne => $formsLigne) {
                foreach ($formsLigne as $type => $form) {
                    if (!$form->isSubmitted()) {
                        continue;
                    }

                    // Même garde que la création de colonne: membre du
                    // projet ou admin global.
                    if (!$this->tacheService->peutCreer($board->projet, $user)) {
                        throw new AccessDeniedException('Action non autorisée.');
                    }

                    $colonne = $board->colonnesParId[$idColonne];
                    $nomAvant = $colonne->getNom();

                    if ('supprimer' === $type) {
                        if (!$form->isValid()) {
                            return BoardSoumission::erreurs($form, 'colonne-' . $idColonne . '-supprimer');
                        }

                        // FK tache.colonne NOT NULL RESTRICT: une colonne
                        // avec des tâches est refusée, pas d'orphelines.
                        $nbTaches = count($board->tachesParColonne[$idColonne] ?? []);

                        if (0 < $nbTaches) {
                            $form->addError(new FormError(sprintf('La colonne contient encore %d tâche%s : videz-la d\'abord.', $nbTaches, 1 < $nbTaches ? 's' : '')));

                            return BoardSoumission::erreurs($form, 'colonne-' . $idColonne . '-supprimer');
                        }

                        $this->tacheService->supprimerColonne($colonne);

                        return BoardSoumission::succes(sprintf('La colonne %s a été supprimée.', $nomAvant));
                    }

                    if (!$form->isValid()) {
                        return BoardSoumission::erreurs($form, 'colonne-' . $idColonne . '-modifier');
                    }

                    // Position résolue avant la modification : un choix
                    // incohérent ne doit pas modifier la colonne.
                    $resolution = $this->resolutionPosition((string) $form->get('position')->getData(), $board->colonnesParId);

                    if ($resolution['invalide']) {
                        $form->get('position')->addError(new FormError('Position invalide.'));

                        return BoardSoumission::erreurs($form, 'colonne-' . $idColonne . '-modifier');
                    }

                    $this->tacheService->modifierColonne(
                        $colonne,
                        (string) $form->get('nom')->getData(),
                        (string) $form->get('type')->getData(),
                        Texte::ouNull($form->get('couleur')->getData()),
                        Texte::ouNull($form->get('icone')->getData()),
                    );

                    $messages = [];

                    if (null !== $resolution['avant']) {
                        $this->tacheService->deplacerColonne($colonne, $board->colonnesParId[$resolution['avant']]);

                        $messages[] = 'Colonne déplacée.';
                    }

                    $messages[] = sprintf('La colonne %s a été modifiée.', $nomAvant);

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
     * Types de colonne (sélecteur des modales) : la clé est le libellé
     * affiché, la valeur soumise (BDD).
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
