<?php

namespace App\Module\Zone\Service;

use App\Module\Country\Entity\Country;
use App\Module\Zone\Entity\Zone;
use App\Module\Zone\Entity\ZoneType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Findet Überschneidungen von PLZ-Bereichen innerhalb eines Zonentyps, Landes und einer Version.
 *
 * Eine Version ist durch "gültig bis" bestimmt: leer = aktueller Bestand, ein Datum = gesicherter
 * Bestand (siehe ZoneVersionService). Zwei Einträge überschneiden sich, wenn sich ihre PLZ-Bereiche
 * (PLZ bis leer = nur PLZ von) überlappen und sie dasselbe "gültig bis" haben. Überschneidungen dürfen
 * gespeichert werden – sie werden nur angezeigt.
 * PLZ werden als Text verglichen – innerhalb eines Landes sind sie gleich lang.
 * Einträge ohne PLZ von werden nicht geprüft.
 *
 * Statt eines SQL-Self-Joins (mehrere Sekunden bei einigen tausend Einträgen) werden die Bereiche
 * einmal geladen, nach PLZ sortiert und nur mit noch "offenen" Bereichen verglichen.
 */
final class ZoneOverlapFinder
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * Überschneidungen für die Einträge einer Listenseite.
     *
     * @param list<Zone> $zones
     *
     * @return array<int, list<Zone>> Zonen-ID => überschneidende Einträge, nach PLZ sortiert
     */
    public function findForZones(array $zones): array
    {
        $analysed = []; // je Typ, Land und Version nur einmal auswerten
        $otherIdsByZone = [];
        foreach ($zones as $zone) {
            if (null === $zone->getId() || null === $zone->getCountry()) {
                continue;
            }
            $key = $zone->getType()->getId().'|'.$zone->getCountry()->getCode().'|'.($zone->getValidTo()?->format('Y-m-d') ?? '');
            $analysed[$key] ??= $this->analyse($zone->getType(), $zone->getCountry(), $zone->getValidTo());
            $otherIds = $analysed[$key][$zone->getId()] ?? [];
            if ([] !== $otherIds) {
                $otherIdsByZone[$zone->getId()] = $otherIds;
            }
        }
        if ([] === $otherIdsByZone) {
            return [];
        }

        /** @var list<Zone> $others */
        $others = $this->entityManager->getRepository(Zone::class)->findBy(
            ['id' => array_values(array_unique(array_merge(...array_values($otherIdsByZone))))],
            ['zipFrom' => 'ASC', 'zipTo' => 'ASC'],
        );
        $byId = [];
        foreach ($others as $other) {
            $byId[$other->getId()] = $other;
        }

        $overlaps = [];
        foreach ($otherIdsByZone as $zoneId => $otherIds) {
            // Reihenfolge von $byId = nach PLZ sortiert
            $overlaps[$zoneId] = array_values(array_intersect_key($byId, array_flip($otherIds)));
        }

        return $overlaps;
    }

    /**
     * Anzahl der Einträge eines Typs, Landes und einer Version, die sich mit mindestens einem anderen überschneiden.
     *
     * @param \DateTimeImmutable|null $validTo Version: null = aktueller Bestand
     */
    public function countOverlapping(ZoneType $type, Country $country, ?\DateTimeImmutable $validTo = null): int
    {
        return count($this->analyse($type, $country, $validTo));
    }

    /**
     * Bewusst ohne Zwischenspeicher: das Ergebnis muss nach dem Speichern sofort stimmen.
     *
     * @return array<int, list<int>> Zonen-ID => IDs der überschneidenden Einträge (nur Einträge mit Überschneidung)
     */
    private function analyse(ZoneType $type, Country $country, ?\DateTimeImmutable $validTo): array
    {
        $overlaps = [];
        $active = []; // Bereiche, deren Ende noch nicht vor dem aktuellen Anfang liegt
        foreach ($this->loadRanges($type, $country, $validTo) as $range) {
            $active = array_filter($active, static fn (array $open): bool => strcmp($open['to'], $range['from']) >= 0);
            foreach ($active as $open) {
                $overlaps[$range['id']][] = $open['id'];
                $overlaps[$open['id']][] = $range['id'];
            }
            $active[] = $range;
        }

        return $overlaps;
    }

    /**
     * PLZ-Bereiche eines Typs, Landes und einer Version, nach PLZ von sortiert.
     *
     * @return list<array{id: int, from: string, to: string}>
     */
    private function loadRanges(ZoneType $type, Country $country, ?\DateTimeImmutable $validTo): array
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('z.id', 'z.zipFrom', 'z.zipTo')
            ->from(Zone::class, 'z')
            ->where('z.type = :type')
            ->andWhere('z.country = :country')
            ->andWhere('z.zipFrom IS NOT NULL')
            ->setParameter('type', $type)
            ->setParameter('country', $country);
        if (null === $validTo) {
            $queryBuilder->andWhere('z.validTo IS NULL');
        } else {
            $queryBuilder->andWhere('z.validTo = :validTo')->setParameter('validTo', $validTo, 'date_immutable');
        }

        $ranges = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'from' => (string) $row['zipFrom'],
            'to' => (string) ($row['zipTo'] ?? $row['zipFrom']),
        ], $queryBuilder->getQuery()->getArrayResult());
        // In PHP sortieren: die Datenbank-Kollation könnte anders sortieren als strcmp.
        usort($ranges, static fn (array $a, array $b): int => strcmp($a['from'], $b['from']));

        return $ranges;
    }
}
