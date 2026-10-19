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
            ->orderBy('p.dateCreation', 'DESC')
            ->addOrderBy('p.id', 'DESC')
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
            ->orderBy('p.id', 'ASC')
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
     * Tous les projets (y compris archivés), du plus récent au plus ancien,
     * avec le nombre de membres et la progression des tâches (terminées =
     * tâches de la colonne " Terminés ", passée en paramètre).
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
            ->addSelect('(SELECT COUNT(mp.utilisateur) FROM App\Entity\MembreProjet mp WHERE mp.projet = p.id) AS DC_nbMembres')
            ->addSelect('(SELECT COUNT(t.id) FROM App\Entity\Tache t JOIN t.colonne c WHERE c.projet = p.id) AS DC_totalTaches')
            ->addSelect('(SELECT COUNT(tc.id) FROM App\Entity\Tache tc JOIN tc.colonne cc WHERE cc.projet = p.id AND cc.nom = :colonneTerminees) AS DC_tachesTerminees')
            ->orderBy('p.dateCreation', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->setParameter('colonneTerminees', $colonneTerminees);

        return $qb->getQuery()->getScalarResult();
    }

    /**
     * Condition commune aux finders utilisateur : créateur du projet ou
     * ligne membre_projet (jointure gauche, le créateur n'a pas
     * obligatoirement de ligne de membre). La table a une clé primaire
     * composite (pas de champ " id "), on teste une FK NOT NULL pour
     * détecter la ligne trouvée par la jointure.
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
