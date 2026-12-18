<?php

namespace App\Module\Country\Repository;

use App\Module\Country\Entity\Country;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Country>
 */
final class CountryRepository extends ServiceEntityRepository
{
    public const DEFAULT_COUNTRY = 'DE';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Country::class);
    }

    /**
     * Auswählbare Länder: alle aktiven, dazu ein bereits zugeordnetes (ggf. deaktiviertes) Land,
     * damit bestehende Einträge beim Bearbeiten ihr Land behalten.
     */
    public function createSelectableQueryBuilder(?Country $include = null): QueryBuilder
    {
        $qb = $this->createQueryBuilder('c')->orderBy('c.name', 'ASC');

        if (null !== $include && '' !== $include->getCode()) {
            return $qb->where('c.active = true OR c.code = :include')->setParameter('include', $include->getCode());
        }

        return $qb->where('c.active = true');
    }

    /**
     * @return list<Country>
     */
    public function findSelectable(?Country $include = null): array
    {
        return $this->createSelectableQueryBuilder($include)->getQuery()->getResult();
    }

    /**
     * Standardland für Listen: Deutschland, falls aktiv, sonst das erste aktive Land nach Name.
     */
    public function findDefault(): ?Country
    {
        $default = $this->findOneBy(['code' => self::DEFAULT_COUNTRY, 'active' => true]);

        return $default ?? ($this->findSelectable()[0] ?? null);
    }
}
