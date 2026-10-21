<?php

namespace App\Service\Board;

use App\Entity\Colonne;
use App\Entity\Sprint;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use App\Service\Tache\TacheService;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Form;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Base commune des services de board (kanban, sprints): factory de
 * formulaires et helpers de position/formulaire partagés.
 */
abstract class AbstractBoardService
{
    protected readonly FormFactoryInterface $factory;

    public function __construct(FormFactoryInterface $factory)
    {
        $this->factory = $factory;
    }

    /**
     * Choix "Avant la tâche" : tâches de chaque colonne dans l'ordre
     * d'affichage, la tâche éditée exclue (on ne se place pas avant soi).
     *
     * @param array<int, list<Tache>> $tachesParColonne
     * @param array<int, Colonne> $colonnesParId
     */
    protected function choixPositionTache(array $tachesParColonne, array $colonnesParId, ?int $idExclure): array
    {
        $choix = ['À la fin' => 'fin'];

        foreach ($colonnesParId as $idColonne => $colonne) {
            $sous = [];
            foreach ($tachesParColonne[$idColonne] ?? [] as $tache) {
                if ($tache->getId() === $idExclure) {
                    continue;
                }
                // Deux tâches au même titre ne doivent pas se neutraliser.
                // Un titre littéral du type "X (id)" peut occuper la cle de
                // desambiguisation : on complete jusqu'a une cle unique.
                $cle = $tache->getTitre();
                while (isset($sous[$cle])) {
                    $cle .= ' (' . $tache->getId() . ')';
                }
                $sous[$cle] = 'avant:' . $tache->getId();
            }
            if ([] === $sous) {
                continue;
            }
            // Deux colonnes au même nom ne doivent pas se neutraliser,
            // meme regle de suffixe que pour les titres de tache.
            $cle = $colonne->getNom();
            while (isset($choix[$cle])) {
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
    protected function choixPositionColonne(array $elements, ?int $idExclu, string $libellDefaut, string $libellDebut): array
    {
        $choix = [
            $libellDefaut => $idExclu !== null ? 'ne-pas' : 'fin',
            $libellDebut => 'debut',
        ];

        foreach ($elements as $id => $element) {
            if ($id === $idExclu) {
                continue;
            }
            // Le suffixe " (id)" peut etre occupe par un nom litteral :
            // on complete jusqu'a une cle unique.
            $cleApr = 'Après : ' . $element->getNom();
            while (isset($choix[$cleApr])) {
                $cleApr .= ' (' . $id . ')';
            }
            $cleAvant = 'Avant : ' . $element->getNom();
            while (isset($choix[$cleAvant])) {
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
    protected function resolutionPosition(string $position, array $elements): array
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
    protected function formulaireTacheCreer(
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
            ->add('priorite', ChoiceType::class, ['label' => 'Priorité', 'choices' => TacheService::PRIORITES, 'data' => 'moyenne'])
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
    protected function optionsEcheance(?\DateTimeInterface $data = null): array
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
    protected function optionsTitre(): array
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
