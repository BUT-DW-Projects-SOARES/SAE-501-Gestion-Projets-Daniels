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
    public function countActifs(): int
    {
        return (int) $this->getEntityManager()
            ->createQuery('SELECT COUNT(p.id) FROM App\Entity\Projet p WHERE p.archive = false')
            ->getSingleScalarResult();
    }

    /**
     * Nombre de projets archivés.
     */
    public function countArchives(): int
    {
        return (int) $this->getEntityManager()
            ->createQuery('SELECT COUNT(p.id) FROM App\Entity\Projet p WHERE p.archive = true')
            ->getSingleScalarResult();
    }

    /**
     * Tous les projets (y compris archivés), du plus récent au plus ancien,
     * avec le nombre de membres et la progression des tâches (terminées =
     * tâches de la colonne « Terminés », passée en paramètre).
     *
     * @return list<array<string, mixed>>
     */
    public function findWithProgression(string $colonneTerminees): array
    {
        // select() remplace, addSelect() ajoute : sans addSelect, seule la
        // dernière expression serait retenue dans le SELECT. Les chemins
        // multi-niveaux (p.createur.prenom) sont interdits dans le SELECT
        // DQL : on joint le créateur pour sélectionner ses champs.
        $qb = $this->createQueryBuilder('p')
            ->join('p.createur', 'u')
            ->select('p.id')
            ->addSelect('p.nom')
            ->addSelect('p.archive')
            ->addSelect('p.dateDebut')
            ->addSelect('p.dateFinPrevue')
            ->addSelect('u.prenom AS createurPrenom')
            ->addSelect('u.nom AS createurNom')
            ->addSelect('(SELECT COUNT(mp.idUtilisateur) FROM App\Entity\MembreProjet mp WHERE mp.idProjet = p.id) AS DC_nbMembres')
            ->addSelect('(SELECT COUNT(t.id) FROM App\Entity\Tache t JOIN t.colonne c WHERE c.projet = p.id) AS DC_totalTaches')
            ->addSelect('(SELECT COUNT(tc.id) FROM App\Entity\Tache tc JOIN tc.colonne cc WHERE cc.projet = p.id AND cc.nom = :colonneTerminees) AS DC_tachesTerminees')
            ->orderBy('p.dateCreation', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->setParameter('colonneTerminees', $colonneTerminees);

        return $qb->getQuery()->getScalarResult();
    }
}
