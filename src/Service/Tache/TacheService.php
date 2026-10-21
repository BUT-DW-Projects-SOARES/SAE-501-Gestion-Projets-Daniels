<?php

namespace App\Service\Tache;

use App\Entity\Colonne;
use App\Entity\Projet;
use App\Entity\Sprint;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use App\Service\Notification\NotificationService;
use App\Service\Projet\ProjetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Règles du CRUD tâche d'un projet : création ouverte aux membres du projet
 * (tout rôle) et à l'admin, édition et suppression gardées par tâche,
 * notification d'attribution (CAP-7) sur création et modification.
 */
final class TacheService
{
    /**
     * Les trois priorités, libellé affiché => valeur BDD : la clé est le
     * libellé, la valeur l'option soumise (ChoiceType scalaire).
     */
    public const PRIORITES = [
        'Basse' => 'basse',
        'Moyenne' => 'moyenne',
        'Urgente' => 'urgente',
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ProjetService $projetService,
        private readonly NotificationService $notificationService,
    ) {
    }

    /**
     * Création : tout membre du projet (chef ou membre) ou admin global.
     */
    public function peutCreer(Projet $projet, Utilisateur $utilisateur): bool
    {
        return $this->projetService->peutVoir($projet, $utilisateur);
    }

    /**
     * Édition : chef_projet, admin global ou responsable de la tâche.
     */
    public function peutModifier(Tache $tache, Utilisateur $utilisateur): bool
    {
        if ($this->projetService->peutGerer($tache->getColonne()->getProjet(), $utilisateur)) {
            return true;
        }

        $responsable = $tache->getResponsable();

        return null !== $responsable && $responsable->getId() === $utilisateur->getId();
    }

    /**
     * Suppression : chef_projet, admin global ou créateur de la tâche;
     * le responsable seul n'y a pas droit.
     */
    public function peutSupprimer(Tache $tache, Utilisateur $utilisateur): bool
    {
        if ($this->projetService->peutGerer($tache->getColonne()->getProjet(), $utilisateur)) {
            return true;
        }

        return $tache->getCreateur()->getId() === $utilisateur->getId();
    }

    public function creer(
        Utilisateur $createur,
        string $titre,
        ?string $description,
        string $priorite,
        ?\DateTimeInterface $dateEcheance,
        ?Utilisateur $responsable,
        Colonne $colonne,
        ?Sprint $sprint,
    ): Tache {
        $tache = new Tache();
        $tache->setTitre($titre);
        $tache->setDescription($description);
        $tache->setPriorite($priorite);
        $tache->setDateEcheance($dateEcheance);
        $tache->setResponsable($responsable);
        $tache->setColonne($colonne);
        $tache->setSprint($sprint);
        $tache->setOrdre($this->ordreFinDeColonne($colonne));
        $tache->setCreateur($createur);
        $tache->setDateCreation(new \DateTimeImmutable());
        $this->syncDateTerminaison($tache, $colonne);
        $this->entityManager->persist($tache);
        $this->entityManager->flush();

        // Attribution (CAP-7) : responsable posé et différent du créateur
        // (l'auto-assignation ne notifie personne).
        if (null !== $responsable) {
            $this->notificationService->notifierAttribution($tache, $responsable, $createur);
        }

        return $tache;
    }

    /**
     * Création d'une colonne: même garde que la création de tâche (membre du
     * projet ou admin global), position en fin de projet.
     */
    public function creerColonne(
        Utilisateur $createur,
        Projet $projet,
        string $nom,
        string $type,
        ?string $couleur,
        ?string $icone = null,
    ): Colonne {
        if (!$this->peutCreer($projet, $createur)) {
            throw new AccessDeniedException('Création de colonne refusée.');
        }

        $colonne = new Colonne();
        $colonne->setProjet($projet);
        $colonne->setNom($nom);
        $colonne->setType($type);
        $colonne->setCouleur($couleur);
        $colonne->setIcone($icone);
        $colonne->setOrdre($this->ordreFinDeProjet($projet));
        $this->entityManager->persist($colonne);
        $this->entityManager->flush();

        return $colonne;
    }

    /**
     * Modification d'une colonne: même garde que la création. Le type est
     * la référence des compteurs (renommer la colonne ne change rien).
     */
    public function modifierColonne(Colonne $colonne, string $nom, string $type, ?string $couleur, ?string $icone): void
    {
        $typeAvant = $colonne->getType();
        $colonne->setNom($nom);
        $colonne->setType($type);
        $colonne->setCouleur($couleur);
        $colonne->setIcone($icone);

        if ($typeAvant !== $type) {
            // Changement de type : les tâches de la colonne suivent le
            // nouveau statut (date posée ou vidée).
            foreach ($this->tachesColonne($colonne, null) as $tache) {
                $this->syncDateTerminaison($tache, $colonne);
            }
        }

        $this->entityManager->flush();
    }

    /**
     * Historique de complétion : posée à l'entrée dans une colonne de type
     * fin (la date existante est conservée), vidée quand la tâche en sort.
     */
    private function syncDateTerminaison(Tache $tache, Colonne $colonne): void
    {
        if (Colonne::TYPE_FIN === $colonne->getType()) {
            if (null === $tache->getDateTerminaison()) {
                $tache->setDateTerminaison(new \DateTimeImmutable());
            }
        } elseif (null !== $tache->getDateTerminaison()) {
            $tache->setDateTerminaison(null);
        }
    }

    /**
     * Suppression d'une colonne: FK tache.colonne NOT NULL RESTRICT, une
     * colonne avec des tâches est refusée en base, pas d'orphelines.
     */
    public function supprimerColonne(Colonne $colonne): void
    {
        $this->entityManager->remove($colonne);
        $this->entityManager->flush();
    }

    /**
     * Déplacement d'une colonne (drag-and-drop) : garde vérifiée par le
     * contrôleur, insertion avant $avant (ou en fin si null).
     */
    public function deplacerColonne(Colonne $colonne, ?Colonne $avant): void
    {
        if (null !== $avant && $colonne->getProjet()->getId() !== $avant->getProjet()->getId()) {
            throw new \InvalidArgumentException('La colonne cible doit appartenir au même projet.');
        }

        if (null !== $avant && $avant->getId() === $colonne->getId()) {
            // Insertion avant soi-même : rien à changer.
            return;
        }

        $colonnes = $this->entityManager
            ->createQuery('SELECT c FROM App\Entity\Colonne c WHERE c.projet = :projet ORDER BY c.ordre ASC, c.id ASC')
            ->setParameter('projet', $colonne->getProjet())
            ->getResult();

        $liste = [];
        foreach ($colonnes as $c) {
            if ($c->getId() !== $colonne->getId()) {
                $liste[] = $c;
            }
        }

        $position = count($liste);
        if (null !== $avant) {
            foreach ($liste as $i => $c) {
                if ($c->getId() === $avant->getId()) {
                    $position = $i;
                    break;
                }
            }
        }

        array_splice($liste, $position, 0, [$colonne]);

        $ordre = 0;
        foreach ($liste as $c) {
            $c->setOrdre(++$ordre);
        }

        $this->entityManager->flush();
    }

    public function modifier(
        Tache $tache,
        Utilisateur $acteur,
        string $titre,
        ?string $description,
        string $priorite,
        ?\DateTimeInterface $dateEcheance,
        ?Utilisateur $responsable,
        ?Sprint $sprint,
        ?Colonne $colonne = null,
        ?Tache $avant = null,
    ): void {
        // L'entité est mutée en place : le responsable précédent est capturé
        // avant setResponsable (l'ancienne valeur n'est plus accessible après).
        $responsableAvant = $tache->getResponsable();

        $tache->setTitre($titre);
        $tache->setDescription($description);
        $tache->setPriorite($priorite);
        $tache->setDateEcheance($dateEcheance);
        $tache->setResponsable($responsable);
        $tache->setSprint($sprint);

        if (null !== $avant) {
            // Position choisie dans la modale: même chemin que le
            // drag-and-drop (réindexation 1..n des colonnes touchées).
            $this->deplacer($tache, $colonne ?? $tache->getColonne(), $avant);
        } elseif (null !== $colonne && $colonne->getId() !== $tache->getColonne()->getId()) {
            // Changement de colonne sans position: replacée en fin de
            // colonne cible.
            $tache->setOrdre($this->ordreFinDeColonne($colonne));
            $tache->setColonne($colonne);
            $this->syncDateTerminaison($tache, $colonne);
        }
        // Flush de rattrapage: si deplacer() n'a rien écrit (insertion
        // avant soi-même), les champs sont quand même persistés.
        $this->entityManager->flush();

        // Attribution (CAP-7) : responsable devenu quelqu'un d'autre que le
        // précédent et que l'acteur (le responsable précédent n'est pas notifié).
        if (null !== $responsable
            && $responsable->getId() !== ($responsableAvant?->getId() ?? -1)
            && $responsable->getId() !== $acteur->getId()
        ) {
            $this->notificationService->notifierAttribution($tache, $responsable, $acteur);
        }
    }

    public function supprimer(Tache $tache): void
    {
        $this->entityManager->remove($tache);
        $this->entityManager->flush();
    }

    /**
     * Déplacement de sprint : insertion en fin du sprint cible (ou du
     * groupe sans sprint), colonne kanban inchangée; garde vérifiée par le contrôleur.
     */
    public function deplacerSprint(Tache $tache, ?Sprint $cible): void
    {
        if (null !== $cible && $tache->getColonne()->getProjet()->getId() !== $cible->getProjet()->getId()) {
            throw new \InvalidArgumentException('Le sprint cible doit appartenir au projet de la tâche.');
        }

        if ($cible === $tache->getSprint()) {
            // Même sprint : rien à changer.
            return;
        }

        $tache->setSprint($cible);
        $tache->setOrdre($this->ordreFinDeSprint($tache, $cible));
        $this->entityManager->flush();
    }

    /**
     * Position libre en fin de sprint cible (max + 1), ou en fin du groupe
     * des tâches du projet sans sprint si null.
     */
    private function ordreFinDeSprint(Tache $tache, ?Sprint $cible): int
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('MAX(t.ordre)')
            ->from(Tache::class, 't');

        if (null !== $cible) {
            $qb->where('t.sprint = :cible')->setParameter('cible', $cible);
        } else {
            // Groupe sans sprint restreint au projet de la tâche.
            $qb->where('t.sprint IS NULL')
                ->andWhere('t.colonne IN (SELECT c.id FROM App\Entity\Colonne c WHERE c.projet = :projet)')
                ->setParameter('projet', $tache->getColonne()->getProjet());
        }

        $max = $qb->getQuery()->getSingleScalarResult();

        return (int) ($max ?? 0) + 1;
    }

    /**
     * Déplacement du kanban : insertion avant $avant (ou en fin), un seul
     * flush; garde d'accès vérifiée par le contrôleur.
     */
    public function deplacer(Tache $tache, Colonne $cible, ?Tache $avant): void
    {
        if ($tache->getColonne()->getProjet()->getId() !== $cible->getProjet()->getId()) {
            throw new \InvalidArgumentException('La colonne cible doit appartenir au projet de la tâche.');
        }

        $source = $tache->getColonne();
        $idTache = $tache->getId();

        if (null !== $avant && $avant->getId() === $idTache) {
            // Insertion avant soi-même : rien à changer.
            return;
        }

        $listeCible = $this->tachesColonne($cible, $idTache);
        $position = count($listeCible);
        if (null !== $avant && null !== $avant->getId()) {
            foreach ($listeCible as $i => $t) {
                if ($t->getId() === $avant->getId()) {
                    $position = $i;
                    break;
                }
            }
        }

        array_splice($listeCible, $position, 0, [$tache]);

        $ordre = 0;
        foreach ($listeCible as $t) {
            $t->setOrdre(++$ordre);
        }

        if ($source->getId() !== $cible->getId()) {
            $tache->setColonne($cible);
            $this->syncDateTerminaison($tache, $cible);

            $ordre = 0;
            foreach ($this->tachesColonne($source, $idTache) as $t) {
                $t->setOrdre(++$ordre);
            }
        }

        $this->entityManager->flush();
    }

    /**
     * Tâches d'une colonne ordonnées, l'id exclu (la tâche déplacée)
     * retiré de la liste.
     *
     * @return list<Tache>
     */
    private function tachesColonne(Colonne $colonne, ?int $idExclure): array
    {
        $taches = $this->entityManager
            ->createQuery('SELECT t FROM App\Entity\Tache t WHERE t.colonne = :colonne ORDER BY t.ordre ASC, t.id ASC')
            ->setParameter('colonne', $colonne)
            ->getResult();

        $liste = [];
        foreach ($taches as $tache) {
            if ($tache->getId() !== $idExclure) {
                $liste[] = $tache;
            }
        }

        return $liste;
    }

    /**
     * Position libre en fin de colonne (max + 1), écrite une seule fois,
     * à la création: l'ordre n'est modifiable que par le drag-and-drop.
     */
    private function ordreFinDeColonne(Colonne $colonne): int
    {
        $max = $this->entityManager
            ->createQuery('SELECT MAX(t.ordre) FROM App\Entity\Tache t WHERE t.colonne = :colonne')
            ->setParameter('colonne', $colonne)
            ->getSingleScalarResult();

        return (int) ($max ?? 0) + 1;
    }

    /**
     * Position libre en fin de projet (max + 1) pour une nouvelle colonne.
     */
    private function ordreFinDeProjet(Projet $projet): int
    {
        $max = $this->entityManager
            ->createQuery('SELECT MAX(c.ordre) FROM App\Entity\Colonne c WHERE c.projet = :projet')
            ->setParameter('projet', $projet)
            ->getSingleScalarResult();

        return (int) ($max ?? 0) + 1;
    }
}
