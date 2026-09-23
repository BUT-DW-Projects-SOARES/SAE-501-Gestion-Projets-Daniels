<?php

namespace App\Repository;

use App\Entity\Projet;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Projet>
 */
class ProjetRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Projet::class);
    }

    /**
     * Nombre de projets actifs (non archivés).
     */
    public function countActive(): int
    {
        return $this->countByArchive(false);
    }

    /**
     * Nombre de projets archivés.
     */
    public function countArchived(): int
    {
        return $this->countByArchive(true);
    }

    /**
     * Tous les projets (actifs et archivés), du plus récent au plus ancien
     * (date_creation DESC), chacun avec son nombre de membres et sa
     * progression de tâches : nombre de tâches de ses colonnes terminées
     * (colonne au libellé donné) sur le total, 0 % si aucune tâche.
     *
     * @param string $colonneTerminee libellé de la colonne « terminée »
     *
     * @return list<array{projet: Projet, membres: int, taches: int, terminees: int, progression: int}>
     */
    public function findWithProgression(string $colonneTerminee): array
    {
        $rows = $this->createQueryBuilder('p')
            ->select('p')
            ->addSelect('(SELECT COUNT(mp.idUtilisateur) FROM App\Entity\MembreProjet mp WHERE mp.idProjet = p.id) AS DCMembres')
            ->addSelect('(SELECT COUNT(t.id) FROM App\Entity\Tache t JOIN t.idColonne c WHERE c.idProjet = p.id) AS DCtaches')
            ->addSelect('(SELECT COUNT(t2.id) FROM App\Entity\Tache t2 JOIN t2.idColonne c2 WHERE c2.idProjet = p.id AND c2.nom = :colonneTerminee) AS DCterminees')
            ->orderBy('p.dateCreation', 'DESC')
            ->setParameter('colonneTerminee', $colonneTerminee)
            ->getQuery()
            ->getResult();

        return array_map(
            static fn (array $row): array => [
                'projet' => $row[0],
                'membres' => (int) $row['DCMembres'],
                'taches' => (int) $row['DCtaches'],
                'terminees' => (int) $row['DCterminees'],
                'progression' => 0 === (int) $row['DCtaches'] ? 0 : (int) round(((int) $row['DCterminees']) / ((int) $row['DCtaches']) * 100),
            ],
            $rows,
        );
    }

    private function countByArchive(bool $archive): int
    {
        return (int) $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->where('p.archive = :archive')
            ->setParameter('archive', $archive)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
