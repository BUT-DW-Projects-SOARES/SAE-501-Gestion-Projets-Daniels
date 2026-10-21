<?php

namespace App\Repository;

use App\Entity\Notification;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Notification>
 */
class NotificationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Notification::class);
    }

    /**
     * Badge de la topbar : nombre de notifications non lues d'un utilisateur
     * (index idx_notification_utilisateur, une requete par page, pas de cache).
     */
    public function countNonLues(int $utilisateurId): int
    {
        return (int) $this->createQueryBuilder('n')
            ->select('COUNT(n.id)')
            ->andWhere('n.utilisateur = :utilisateurId')
            ->andWhere('n.lue = :lue')
            ->setParameter('utilisateurId', $utilisateurId)
            ->setParameter('lue', false)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Highlight du board : identifiants des tâches pour lesquelles
     * l'utilisateur a une notification non lue sur le projet.
     *
     * @return list<int>
     */
    public function idsTachesNonLuesProjet(int $utilisateurId, int $projetId): array
    {
        $lignes = $this->createQueryBuilder('n')
            ->select('DISTINCT t.id AS idTache')
            ->join('n.tache', 't')
            ->join('t.colonne', 'c')
            ->join('c.projet', 'p')
            ->andWhere('n.utilisateur = :utilisateurId')
            ->andWhere('n.lue = :lue')
            ->andWhere('p.id = :projetId')
            ->setParameter('utilisateurId', $utilisateurId)
            ->setParameter('lue', false)
            ->setParameter('projetId', $projetId)
            ->getQuery()
            ->getScalarResult();

        return array_map(static fn (array $ligne): int => (int) $ligne['idTache'], $lignes);
    }

    /**
     * Notifications d'un utilisateur, antéchronologiques (l'ancrage date
     * identique est départagé par l'id).
     *
     * @return list<Notification>
     */
    public function findUtilisateur(int $utilisateurId): array
    {
        return $this->createQueryBuilder('n')
            ->andWhere('n.utilisateur = :utilisateurId')
            ->setParameter('utilisateurId', $utilisateurId)
            ->orderBy('n.dateCreation', \SortDirection::Descending)
            ->addOrderBy('n.id', \SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Deduplication : une notification par (utilisateur, tache, type),
     * controle d'existence avant insertion (hooks et commande echeance).
     */
    public function existePour(int $tacheId, string $type, int $utilisateurId): bool
    {
        return null !== $this->createQueryBuilder('n')
            ->andWhere('n.tache = :tacheId')
            ->andWhere('n.type = :type')
            ->andWhere('n.utilisateur = :utilisateurId')
            ->setParameter('tacheId', $tacheId)
            ->setParameter('type', $type)
            ->setParameter('utilisateurId', $utilisateurId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Marquage lu d'une ligne (celle d'un utilisateur) : nombre de lignes
     * effectivement passees en lue.
     */
    public function marquerLue(int $id, int $utilisateurId): int
    {
        return (int) $this->getEntityManager()
            ->createQuery('UPDATE App\Entity\Notification n SET n.lue = :lue WHERE n.id = :id AND n.utilisateur = :utilisateurId')
            ->setParameter('lue', true)
            ->setParameter('id', $id)
            ->setParameter('utilisateurId', $utilisateurId)
            ->execute();
    }

    /**
     * "Tout marquer comme lu" : toutes les lignes non lues d'un utilisateur.
     *
     * @return int Nombre de lignes passees en lue.
     */
    public function marquerLuesUtilisateur(int $utilisateurId): int
    {
        return (int) $this->getEntityManager()
            ->createQuery('UPDATE App\Entity\Notification n SET n.lue = :lue WHERE n.utilisateur = :utilisateurId AND n.lue = :nonLue')
            ->setParameter('lue', true)
            ->setParameter('nonLue', false)
            ->setParameter('utilisateurId', $utilisateurId)
            ->execute();
    }

    /**
     * "Vider l'historique" : toutes les lignes de l'utilisateur, lues et
     * non lues.
     *
     * @return int Nombre de lignes supprimees.
     */
    public function supprimerHistoriqueUtilisateur(int $utilisateurId): int
    {
        return (int) $this->getEntityManager()
            ->createQuery('DELETE FROM App\Entity\Notification n WHERE n.utilisateur = :utilisateurId')
            ->setParameter('utilisateurId', $utilisateurId)
            ->execute();
    }

    /**
     * Surveillance admin, lecture seule : toutes les notifications de la
     * plateforme (tous utilisateurs), antéchronologiques, optionnellement
     * filtrees par type et par statut lu.
     *
     * @return list<Notification>
     */
    public function findToutes(?string $type = null, ?bool $lue = null): array
    {
        $qb = $this->createQueryBuilder('n')
            ->orderBy('n.dateCreation', \SortDirection::Descending)
            ->addOrderBy('n.id', \SortDirection::Descending);

        if (null !== $type) {
            $qb->andWhere('n.type = :type')->setParameter('type', $type);
        }

        if (null !== $lue) {
            $qb->andWhere('n.lue = :lue')->setParameter('lue', $lue);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Compteurs admin : total + nombre de notifications par type connu.
     * Les types inconnus (donnees legacy) comptent dans le total seulement.
     */
    public function countParType(): array
    {
        $compteurs = [
            'total' => 0,
            Notification::TYPE_ATTRIBUTION => 0,
            Notification::TYPE_ECHEANCE_PROCHE => 0,
            Notification::TYPE_ECHEANCE_RETARD => 0,
        ];

        // Alias nommes : getScalarResult() cle sur les alias, pas sur des
        // indexes numeriques.
        foreach ($this->createQueryBuilder('n')
            ->select('n.type AS type', 'COUNT(n.id) AS total')
            ->groupBy('n.type')
            ->getQuery()
            ->getScalarResult() as $ligne) {
            $compteurs['total'] += (int) $ligne['total'];

            if (isset($compteurs[$ligne['type']])) {
                $compteurs[$ligne['type']] = (int) $ligne['total'];
            }
        }

        return $compteurs;
    }
}
