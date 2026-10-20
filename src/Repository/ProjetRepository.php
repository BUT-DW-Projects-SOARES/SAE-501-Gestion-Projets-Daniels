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
     * Projets de l'utilisateur (créateur OU membre) selon l'état d'archivage,
     * du plus récent au plus ancien.
     *
     * @return list<Projet>
     */
    public function findUtilisateur(int $utilisateurId, bool $archive): array
    {
        return $this->qbUtilisateur($utilisateurId, $archive)
            ->orderBy('p.dateCreation', \SortDirection::Descending)
            ->addOrderBy('p.id', \SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Premier projet actif de l'utilisateur, id croissant (cible du
     * redirigeur /home).
     */
    public function findPremierActifUtilisateur(int $utilisateurId): ?Projet
    {
        return $this->qbUtilisateur($utilisateurId, false)
            ->orderBy('p.id', \SortDirection::Ascending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Rôle de l'utilisateur dans le projet (ligne membre_projet) :
     * " chef_projet ", " membre ", null s'il n'est pas membre.
     */
    public function findRoleUtilisateur(int $utilisateurId, int $projetId): ?string
    {
        // requête scalaire : getScalarResult() renvoie une liste de tableaux,
        // pas un scalar (getOneOrNullResult() donnerait une ligne array).
        $lignes = $this->getEntityManager()
            ->createQuery('SELECT mp.role FROM App\Entity\MembreProjet mp WHERE mp.utilisateur = :utilisateurId AND mp.projet = :projetId')
            ->setParameter('utilisateurId', $utilisateurId)
            ->setParameter('projetId', $projetId)
            ->getScalarResult();

        return [] === $lignes ? null : (string) $lignes[0]['role'];
    }

    /**
     * Tous les rôles de l'utilisateur, une seule requête (badges de la page
     * projets) : [projetId => role].
     *
     * @return array<int, string>
     */
    public function findRolesUtilisateur(int $utilisateurId): array
    {
        // Chemin multi-niveau (mp.projet.id) interdit en DQL : jointure explicite.
        $lignes = $this->getEntityManager()
            ->createQuery('SELECT p.id AS projetId, mp.role FROM App\Entity\MembreProjet mp JOIN mp.projet p WHERE mp.utilisateur = :utilisateurId')
            ->setParameter('utilisateurId', $utilisateurId)
            ->getScalarResult();

        $roles = [];
        foreach ($lignes as $ligne) {
            $roles[(int) $ligne['projetId']] = (string) $ligne['role'];
        }

        return $roles;
    }

    /**
     * Tous les projets (y compris archivés), du plus récent au plus ancien,
     * avec le nombre de membres et les tâches des colonnes de type fin.
     *
     * @return list<array<string, mixed>>
     */
    public function findWithProgression(string $typeTerminees): array
    {
        // select() remplace, addSelect() ajoute, d'où l'enchaînement. Les chemins
        // multi-niveaux sont interdits en SELECT DQL, d'où la jointure du créateur.
        $qb = $this->createQueryBuilder('p')
            ->join('p.createur', 'u')
            ->select('p.id')
            ->addSelect('p.nom')
            ->addSelect('p.archive')
            ->addSelect('p.dateDebut')
            ->addSelect('p.dateFinPrevue')
            ->addSelect('u.prenom AS createurPrenom')
            ->addSelect('u.nom AS createurNom')
            ->addSelect('(SELECT COUNT(mp.utilisateur) FROM App\Entity\MembreProjet mp WHERE mp.projet = p.id) AS DC_nbMembres')
            ->addSelect('(SELECT COUNT(t.id) FROM App\Entity\Tache t JOIN t.colonne c WHERE c.projet = p.id) AS DC_totalTaches')
            ->addSelect('(SELECT COUNT(tc.id) FROM App\Entity\Tache tc JOIN tc.colonne cc WHERE cc.projet = p.id AND cc.type = :typeTerminees) AS DC_tachesTerminees')
            ->orderBy('p.dateCreation', \SortDirection::Descending)
            ->addOrderBy('p.id', \SortDirection::Descending)
            ->setParameter('typeTerminees', $typeTerminees);

        return $qb->getQuery()->getScalarResult();
    }

    /**
     * Condition commune aux finders utilisateur : créateur du projet ou ligne
     * membre_projet en jointure gauche (PK composite : pas de champ "id").
     */
    private function qbUtilisateur(int $utilisateurId, bool $archive): \Doctrine\ORM\QueryBuilder
    {
        return $this->createQueryBuilder('p')
            ->leftJoin('App\Entity\MembreProjet', 'mp', 'WITH', 'mp.projet = p.id AND mp.utilisateur = :utilisateurId')
            ->andWhere('p.createur = :utilisateurId OR mp.utilisateur IS NOT NULL')
            ->andWhere('p.archive = :archive')
            ->setParameter('utilisateurId', $utilisateurId)
            ->setParameter('archive', $archive);
    }
}
