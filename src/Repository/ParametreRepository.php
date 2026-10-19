<?php

namespace App\Repository;

use App\Entity\Parametre;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Parametre>
 */
class ParametreRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Parametre::class);
    }

    /**
     * Le réglage portant la clé, null si la table " parametre " n'en
     * compte pas (la valeur effective retombe alors sur son défaut
     * d'env/config).
     */
    public function findByCle(?string $cle): ?Parametre
    {
        if (null === $cle || '' === $cle) {
            return null;
        }

        return $this->findOneBy(['cle' => $cle]);
    }
}
