<?php

namespace App\Module\Product\Repository;

use App\Module\Product\Entity\Product;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Product>
 */
final class ProductRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Product::class);
    }

    /**
     * Alle Produkte in der gepflegten Reihenfolge.
     *
     * @return list<Product>
     */
    public function findAllOrdered(): array
    {
        return $this->createQueryBuilder('p')
            ->orderBy('p.sortOrder')
            ->addOrderBy('p.code')
            ->getQuery()
            ->getResult();
    }
}
