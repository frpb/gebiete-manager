<?php

namespace App\Module\Hub\Repository;

use App\Module\Hub\Entity\Hub;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Hub>
 */
final class HubRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Hub::class);
    }

    /**
     * Alle Hubs in der gepflegten Reihenfolge.
     *
     * @return list<Hub>
     */
    public function findAllOrdered(): array
    {
        return $this->createQueryBuilder('h')
            ->orderBy('h.sortOrder')
            ->addOrderBy('h.code')
            ->getQuery()
            ->getResult();
    }
}
