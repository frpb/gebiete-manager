<?php

namespace App\Module\Zone\Service;

use App\Module\PostalZone\Service\PostalZoneTakeover;
use Doctrine\DBAL\Connection;

/**
 * Zonen-Versionen über "gültig bis" (zon_valid_to):
 *   - leer (NULL) = aktueller Bestand, in der Zonenliste bearbeitbar;
 *   - ein Datum   = gesicherte Version, nur lesbar.
 *
 * "Neue Version anlegen" kopiert den kompletten aktuellen Bestand (alle Zonentypen und Länder)
 * und schreibt das gewählte Datum in "gültig bis" der Kopien. Der aktuelle Bestand bleibt unverändert.
 *
 * Aufschläge (ssur_surcharge, sur_valid_to) und internationale Zonen (sizo_international_zone, izo_valid_to) sind
 * genauso versioniert und werden beim Anlegen, Löschen und Wiederherstellen einer Version mitbehandelt.
 *
 * Partner-, Produkt- und Hub-Stammdaten (srel_partner_version, sprd_product_version, shub_hub_version) werden beim
 * Anlegen eingefroren: Relid, Kürzel, Name, Adressen, Hub-Teilnahme, Produktausschluss bzw. Produkt aktiv/Reihenfolge
 * bzw. Hub-Name/Reihenfolge/Standort. Ebenso die Entfernungen von den Abgangsorten der Partner (sdis_distance_version),
 * aus denen der Export die DE-Zonen berechnet, und die Zustell-PLZ der Postleitzahlen (spst_postal_code_version).
 * Exporte einer Version lesen diese Kopie. Beim Löschen einer Version verschwindet sie mit. Beim Wiederherstellen werden
 * Partner, Produkte und Hubs aus der Kopie zurückgeholt (restoreMasterData); seit der Version neu angelegte bleiben
 * erhalten. Postleitzahlen und Entfernungs-Zwischenspeicher bleiben unverändert: Sie kommen aus dem Post-Import bzw.
 * vom Entfernungsdienst und sind in der Version nur teilweise gesichert.
 */
final class ZoneVersionService
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Vorhandene gesicherte Versionen, neueste zuerst.
     *
     * @return list<array{validTo: \DateTimeImmutable, count: int}>
     */
    public function listVersions(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT zon_valid_to AS valid_to, COUNT(*) AS cnt FROM szon_zone WHERE zon_valid_to IS NOT NULL GROUP BY zon_valid_to ORDER BY zon_valid_to DESC'
        );

        return array_map(static fn (array $row): array => [
            'validTo' => new \DateTimeImmutable((string) $row['valid_to']),
            'count' => (int) $row['cnt'],
        ], $rows);
    }

    /**
     * Alle Versionen = alle verschiedenen "gültig bis" (DISTINCT zon_valid_to): zuerst der aktuelle
     * Bestand (validTo null), dann die gesicherten Versionen, neueste zuerst.
     * Grundlage für die Versionsübersicht im Dashboard (später je Version CSV-Download).
     *
     * @return list<array{validTo: ?\DateTimeImmutable, count: int}>
     */
    public function listAllVersions(): array
    {
        return [
            ['validTo' => null, 'count' => $this->countCurrent()],
            ...$this->listVersions(),
        ];
    }

    public function countCurrent(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM szon_zone WHERE zon_valid_to IS NULL');
    }

    /** Version aus einem Parameter JJJJ-MM-TT (z. B. ?version=) – nur wenn es eine gesicherte Version mit diesem Datum gibt. */
    public function resolveVersionParameter(mixed $input): ?\DateTimeImmutable
    {
        $input = is_string($input) ? trim($input) : '';
        if ('' === $input) {
            return null;
        }
        $version = \DateTimeImmutable::createFromFormat('!Y-m-d', $input);

        return false !== $version && $version->format('Y-m-d') === $input && $this->versionExists($version) ? $version : null;
    }

    public function versionExists(\DateTimeImmutable $validTo): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT 1 FROM szon_zone WHERE zon_valid_to = ? LIMIT 1',
            [$validTo->format('Y-m-d')],
        );
    }

    /**
     * Löscht eine gesicherte Version komplett (alle Einträge mit diesem "gültig bis").
     * Der aktuelle Bestand (gültig bis leer) ist davon nie betroffen – die Abfrage trifft nur das Datum.
     *
     * @return int Anzahl der gelöschten Einträge
     */
    public function deleteVersion(\DateTimeImmutable $validTo): int
    {
        if (!$this->versionExists($validTo)) {
            throw new \DomainException(sprintf('Eine Version gültig ab %s gibt es nicht.', $validTo->format('d.m.Y')));
        }

        return $this->connection->transactional(static function (Connection $connection) use ($validTo): int {
            // Produktverweise ausdrücklich mitlöschen (zusätzlich zu ON DELETE CASCADE in der Datenbank).
            $connection->executeStatement(
                'DELETE FROM szon_zone_product WHERE zzp_zonid IN (SELECT zon_zonid FROM szon_zone WHERE zon_valid_to = ?)',
                [$validTo->format('Y-m-d')],
            );
            $connection->executeStatement(
                'DELETE FROM ssur_surcharge WHERE sur_valid_to IS NOT NULL AND sur_valid_to = ?',
                [$validTo->format('Y-m-d')],
            );
            $connection->executeStatement(
                'DELETE FROM sizo_international_zone WHERE izo_valid_to IS NOT NULL AND izo_valid_to = ?',
                [$validTo->format('Y-m-d')],
            );
            $connection->executeStatement('DELETE FROM srel_partner_version WHERE pve_valid_to = ?', [$validTo->format('Y-m-d')]);
            $connection->executeStatement('DELETE FROM sprd_product_version WHERE ppv_valid_to = ?', [$validTo->format('Y-m-d')]);
            $connection->executeStatement('DELETE FROM shub_hub_version WHERE hve_valid_to = ?', [$validTo->format('Y-m-d')]);
            $connection->executeStatement('DELETE FROM sdis_distance_version WHERE dve_valid_to = ?', [$validTo->format('Y-m-d')]);
            $connection->executeStatement('DELETE FROM spst_postal_code_version WHERE pcv_valid_to = ?', [$validTo->format('Y-m-d')]);
            $connection->executeStatement('DELETE FROM szon_version_info WHERE vin_valid_to = ?', [$validTo->format('Y-m-d')]);

            return (int) $connection->executeStatement(
                'DELETE FROM szon_zone WHERE zon_valid_to IS NOT NULL AND zon_valid_to = ?',
                [$validTo->format('Y-m-d')],
            );
        });
    }

    /**
     * Stellt eine gesicherte Version als aktuellen Bestand wieder her: Der aktuelle Bestand
     * (gültig bis leer) wird gelöscht und durch eine Kopie der Version mit leerem "gültig bis" ersetzt.
     * Partner, Produkte und Hubs werden auf den Stand der Version gesetzt, ihre Entfernungen wieder bereitgestellt.
     * Die gesicherte Version selbst bleibt erhalten. Alles in einer Transaktion – bei einem Fehler
     * bleibt der aktuelle Bestand unverändert.
     *
     * @return array{deleted: int, restored: int, partners: int, products: int, hubs: int} partners/products/hubs: Anzahl
     *                                                                                   aus der Version (0 = nicht gesichert)
     */
    public function restoreVersion(\DateTimeImmutable $validTo): array
    {
        if (!$this->versionExists($validTo)) {
            throw new \DomainException(sprintf('Eine Version gültig ab %s gibt es nicht.', $validTo->format('d.m.Y')));
        }

        return $this->connection->transactional(function (Connection $connection) use ($validTo): array {
            $masterData = $this->restoreMasterData($connection, $validTo->format('Y-m-d'));
            $connection->executeStatement('DELETE FROM szon_zone_product WHERE zzp_zonid IN (SELECT zon_zonid FROM szon_zone WHERE zon_valid_to IS NULL)');
            $deleted = (int) $connection->executeStatement('DELETE FROM szon_zone WHERE zon_valid_to IS NULL');
            $restored = $this->copyZones($connection, 'zon_valid_to = ?', [$validTo->format('Y-m-d')], null);
            // Aufschläge nur ersetzen, wenn die Version welche hat (ältere Versionen ohne Aufschläge lassen sie stehen).
            if ($connection->fetchOne('SELECT 1 FROM ssur_surcharge WHERE sur_valid_to = ? LIMIT 1', [$validTo->format('Y-m-d')])) {
                $connection->executeStatement('DELETE FROM ssur_surcharge WHERE sur_valid_to IS NULL');
                $this->copySurcharges($connection, 'sur_valid_to = ?', [$validTo->format('Y-m-d')], null);
            }
            if ($connection->fetchOne('SELECT 1 FROM sizo_international_zone WHERE izo_valid_to = ? LIMIT 1', [$validTo->format('Y-m-d')])) {
                $connection->executeStatement('DELETE FROM sizo_international_zone WHERE izo_valid_to IS NULL');
                $this->copyInternationalZones($connection, 'izo_valid_to = ?', [$validTo->format('Y-m-d')], null);
            }

            // Entfernungen der Version wieder bereitstellen (inzwischen evtl. gelöscht); vorhandene bleiben unverändert.
            $connection->executeStatement(
                'INSERT IGNORE INTO sdis_distance (dis_from_cntcode, dis_from_plz, dis_to_cntcode, dis_to_plz, dis_km, dis_fetched_at)
                 SELECT dve_from_cntcode, dve_from_plz, dve_to_cntcode, dve_to_plz, dve_km, NOW() FROM sdis_distance_version WHERE dve_valid_to = ?',
                [$validTo->format('Y-m-d')],
            );

            return ['deleted' => $deleted, 'restored' => $restored, ...$masterData];
        });
    }

    /**
     * Setzt Produkte, Hubs und Partner (mit Adressen, Hub-Teilnahme und Produktausschluss) auf den Stand der Version.
     * Seitdem gelöschte werden mit ihrer alten ID wieder angelegt, seitdem neu angelegte bleiben unverändert.
     * Eine Version ohne Kopie (angelegt vor der Versionierung dieser Daten) lässt die jeweiligen Daten stehen.
     *
     * @return array{partners: int, products: int, hubs: int}
     */
    private function restoreMasterData(Connection $connection, string $validTo): array
    {
        // Zuerst Produkte und Hubs: Die Zuordnungen der Partner verweisen darauf.
        $products = (int) $connection->fetchOne('SELECT COUNT(*) FROM sprd_product_version WHERE ppv_valid_to = ?', [$validTo]);
        $connection->executeStatement(
            'INSERT INTO sprd_product (prd_code, prd_name, prd_active, prd_sort)
             SELECT ppv_prdcode, ppv_name, ppv_active, COALESCE(ppv_sort, 0) FROM sprd_product_version WHERE ppv_valid_to = ?
             ON DUPLICATE KEY UPDATE prd_name = ppv_name, prd_active = ppv_active, prd_sort = COALESCE(ppv_sort, prd_sort)',
            [$validTo],
        );
        $hubs = (int) $connection->fetchOne('SELECT COUNT(*) FROM shub_hub_version WHERE hve_valid_to = ?', [$validTo]);
        $connection->executeStatement(
            'INSERT INTO shub_hub (hub_code, hub_name, hub_sort, hub_lat, hub_lng)
             SELECT hve_code, hve_name, hve_sort, hve_lat, hve_lng FROM shub_hub_version WHERE hve_valid_to = ?
             ON DUPLICATE KEY UPDATE hub_name = hve_name, hub_sort = hve_sort, hub_lat = hve_lat, hub_lng = hve_lng',
            [$validTo],
        );

        $partners = $connection->fetchAllAssociative('SELECT * FROM srel_partner_version WHERE pve_valid_to = ?', [$validTo]);
        if ([] === $partners) {
            return ['partners' => 0, 'products' => $products, 'hubs' => $hubs];
        }

        // Relid und Kürzel sind eindeutig: Hat ein seit der Version neu angelegter Partner sie übernommen, abbrechen.
        $conflict = $connection->fetchAssociative(
            'SELECT p.rel_name AS name, v.pve_name AS old_name, p.rel_relid = v.pve_relid AS same_relid, v.pve_relid AS relid, v.pve_bez AS bez
             FROM srel_partner_version v
             JOIN srel_partner p ON p.rel_relid = v.pve_relid OR p.rel_bez = v.pve_bez
             WHERE v.pve_valid_to = ? AND NOT EXISTS (SELECT 1 FROM srel_partner_version x WHERE x.pve_valid_to = v.pve_valid_to AND x.pve_rel_id = p.rel_id)
             LIMIT 1',
            [$validTo],
        );
        if (false !== $conflict) {
            throw new \DomainException(sprintf(
                'Die Version wurde nicht wiederhergestellt: %s gehört in der Version zu „%s“, ist aber inzwischen an den neueren Partner „%s“ vergeben. Bitte dort ändern und erneut versuchen.',
                $conflict['same_relid'] ? 'Die Relid '.$conflict['relid'] : 'Das Kürzel '.$conflict['bez'],
                $conflict['old_name'],
                $conflict['name'],
            ));
        }

        // Relid und Kürzel zuerst freimachen, damit auch ein Tausch zwischen zwei Partnern möglich ist.
        $connection->executeStatement(
            'UPDATE srel_partner SET rel_relid = -rel_id, rel_bez = NULL
             WHERE rel_id IN (SELECT pve_rel_id FROM srel_partner_version WHERE pve_valid_to = ?)',
            [$validTo],
        );

        $current = $connection->fetchAllAssociativeIndexed('SELECT rel_id, rel_billing_adrid, rel_delivery_adrid FROM srel_partner');
        foreach ($partners as $partner) {
            $id = (int) $partner['pve_rel_id'];
            $existing = $current[$id] ?? null;
            $oldDeliveryId = $existing['rel_delivery_adrid'] ?? null;
            $deliveryId = null === $partner['pve_delivery_cntcode'] ? null : $this->restoreAddress($connection, $partner, 'delivery', $oldDeliveryId);
            $values = [
                'rel_relid' => $partner['pve_relid'],
                'rel_bez' => $partner['pve_bez'],
                'rel_name' => $partner['pve_name'],
                'rel_ustid' => $partner['pve_ustid'],
                'rel_fon' => $partner['pve_fon'],
                'rel_active' => $partner['pve_active'],
                'rel_lat' => $partner['pve_lat'],
                'rel_lng' => $partner['pve_lng'],
                'rel_billing_adrid' => $this->restoreAddress($connection, $partner, 'billing', $existing['rel_billing_adrid'] ?? null),
                'rel_delivery_adrid' => $deliveryId,
            ];
            if (null === $existing) {
                $connection->insert('srel_partner', ['rel_id' => $id] + $values);
            } else {
                $connection->update('srel_partner', $values, ['rel_id' => $id]);
            }
            // Die Version hatte keine Lieferadresse: die seitdem ergänzte entfernen.
            if (null === $deliveryId && null !== $oldDeliveryId) {
                $connection->delete('sadr_address', ['adr_adrid' => $oldDeliveryId]);
            }

            $connection->delete('srel_partner_hub', ['rph_relid' => $id]);
            foreach (array_filter(explode(',', (string) $partner['pve_hubs'])) as $code) {
                $connection->insert('srel_partner_hub', ['rph_relid' => $id, 'rph_hubcode' => $code]);
            }
            $connection->delete('srel_partner_product', ['rpp_relid' => $id]);
            foreach (array_filter(explode(',', (string) $partner['pve_excluded_products'])) as $code) {
                $connection->insert('srel_partner_product', ['rpp_relid' => $id, 'rpp_prdcode' => $code]);
            }
        }

        return ['partners' => \count($partners), 'products' => $products, 'hubs' => $hubs];
    }

    /**
     * Schreibt eine Adresse der Version ("billing" oder "delivery") in die vorhandene Adresse oder legt sie neu an.
     *
     * @param array<string, mixed> $partner Zeile aus srel_partner_version
     *
     * @return int ID der Adresse
     */
    private function restoreAddress(Connection $connection, array $partner, string $kind, int|string|null $addressId): int
    {
        $values = [
            'adr_name' => $partner['pve_'.$kind.'_name'],
            'adr_street' => $partner['pve_'.$kind.'_street'],
            'adr_postcode' => $partner['pve_'.$kind.'_postcode'],
            'adr_location' => $partner['pve_'.$kind.'_location'],
            'adr_cntcode' => $partner['pve_'.$kind.'_cntcode'],
        ];
        if (null !== $addressId) {
            $connection->update('sadr_address', $values, ['adr_adrid' => $addressId]);

            return (int) $addressId;
        }
        $connection->insert('sadr_address', $values);

        return (int) $connection->lastInsertId();
    }

    /**
     * Kopiert alle aktuellen Zonen (gültig bis leer) mit dem Datum als "gültig bis".
     *
     * @return int Anzahl der angelegten Einträge
     */
    public function createVersion(\DateTimeImmutable $validTo): int
    {
        if ($this->versionExists($validTo)) {
            throw new \DomainException(sprintf('Für den %s gibt es bereits eine Version.', $validTo->format('d.m.Y')));
        }

        return $this->connection->transactional(function (Connection $connection) use ($validTo): int {
            $this->copySurcharges($connection, 'sur_valid_to IS NULL', [], $validTo->format('Y-m-d'));
            $this->copyInternationalZones($connection, 'izo_valid_to IS NULL', [], $validTo->format('Y-m-d'));
            $this->copyMasterData($connection, $validTo->format('Y-m-d'));
            // Zeitpunkt der Anlage: Grundlage für "geändert seit der letzten Version" (VersionChangeTracker).
            $connection->executeStatement(
                'REPLACE INTO szon_version_info (vin_valid_to, vin_created_at) VALUES (?, NOW())',
                [$validTo->format('Y-m-d')],
            );

            return $this->copyZones($connection, 'zon_valid_to IS NULL', [], $validTo->format('Y-m-d'));
        });
    }

    /**
     * Friert die aktuellen Partner- (inkl. Adressen, Hubs, Produktausschluss), Produkt- und Hub-Stammdaten sowie die
     * gespeicherten Entfernungen von den Abgangsorten der Partner und die Zustell-PLZ für die Version ein.
     */
    private function copyMasterData(Connection $connection, string $validTo): void
    {
        $connection->executeStatement(
            'INSERT INTO srel_partner_version (pve_valid_to, pve_rel_id, pve_relid, pve_bez, pve_name, pve_ustid, pve_fon, pve_active, pve_lat, pve_lng,
                pve_billing_name, pve_billing_street, pve_billing_postcode, pve_billing_location, pve_billing_cntcode,
                pve_delivery_name, pve_delivery_street, pve_delivery_postcode, pve_delivery_location, pve_delivery_cntcode,
                pve_hubs, pve_excluded_products)
             SELECT ?, p.rel_id, p.rel_relid, p.rel_bez, p.rel_name, p.rel_ustid, p.rel_fon, p.rel_active, p.rel_lat, p.rel_lng,
                b.adr_name, b.adr_street, b.adr_postcode, b.adr_location, b.adr_cntcode,
                d.adr_name, d.adr_street, d.adr_postcode, d.adr_location, d.adr_cntcode,
                (SELECT GROUP_CONCAT(ph.rph_hubcode ORDER BY h.hub_sort, h.hub_code SEPARATOR \',\') FROM srel_partner_hub ph JOIN shub_hub h ON h.hub_code = ph.rph_hubcode WHERE ph.rph_relid = p.rel_id),
                (SELECT GROUP_CONCAT(pp.rpp_prdcode ORDER BY pr.prd_sort, pr.prd_code SEPARATOR \',\') FROM srel_partner_product pp JOIN sprd_product pr ON pr.prd_code = pp.rpp_prdcode WHERE pp.rpp_relid = p.rel_id)
             FROM srel_partner p
             LEFT JOIN sadr_address b ON b.adr_adrid = p.rel_billing_adrid
             LEFT JOIN sadr_address d ON d.adr_adrid = p.rel_delivery_adrid',
            [$validTo],
        );
        $connection->executeStatement(
            'INSERT INTO sprd_product_version (ppv_valid_to, ppv_prdcode, ppv_name, ppv_active, ppv_sort)
             SELECT ?, prd_code, prd_name, prd_active, prd_sort FROM sprd_product',
            [$validTo],
        );
        $connection->executeStatement(
            'INSERT INTO shub_hub_version (hve_valid_to, hve_code, hve_name, hve_sort, hve_lat, hve_lng)
             SELECT ?, hub_code, hub_name, hub_sort, hub_lat, hub_lng FROM shub_hub',
            [$validTo],
        );
        // Entfernungen von den Abgangsorten der Partner (Liefer-, sonst Rechnungsanschrift), damit die DE-Zonen der
        // Version nicht vom Zwischenspeicher sdis_distance abhängen (der kann geleert oder neu gefüllt werden).
        $connection->executeStatement(
            'INSERT INTO sdis_distance_version (dve_valid_to, dve_from_cntcode, dve_from_plz, dve_to_cntcode, dve_to_plz, dve_km)
             SELECT ?, d.dis_from_cntcode, d.dis_from_plz, d.dis_to_cntcode, d.dis_to_plz, d.dis_km
             FROM sdis_distance d
             WHERE d.dis_km IS NOT NULL AND EXISTS (
                 SELECT 1 FROM srel_partner p JOIN sadr_address a ON a.adr_adrid = COALESCE(p.rel_delivery_adrid, p.rel_billing_adrid)
                 WHERE a.adr_cntcode = d.dis_from_cntcode AND a.adr_postcode = d.dis_from_plz
             )',
            [$validTo],
        );
        // Zustell-PLZ zum Zeitpunkt der Version (ohne Ortsteile): welche PLZ galten damals, auch nach einem neuen Import.
        $connection->executeStatement(
            'INSERT INTO spst_postal_code_version (pcv_valid_to, pcv_cntcode, pcv_plz, pcv_oname, pcv_ozusatz, pcv_plz_art,
                pcv_gemeinde, pcv_kreis, pcv_regierungsbezirk, pcv_bundesland, pcv_source)
             SELECT DISTINCT ?, pst_cntcode, pst_plz, pst_oname, pst_ozusatz, pst_plz_art,
                pst_gemeinde, pst_kreis, pst_regierungsbezirk, pst_bundesland, pst_source
             FROM spst_postal_code WHERE pst_plz_art LIKE ?',
            [$validTo, PostalZoneTakeover::DELIVERY_ART_PREFIX.'%'],
        );
    }

    /**
     * Kopiert internationale Zonen (Bedingung $where) mit neuem "gültig bis" ($newValidTo, null = aktueller Stand).
     *
     * @param list<mixed> $params Parameter für $where
     */
    private function copyInternationalZones(Connection $connection, string $where, array $params, ?string $newValidTo): int
    {
        return (int) $connection->executeStatement(
            'INSERT INTO sizo_international_zone (izo_cntcode, izo_zip_from, izo_zip_to, izo_zone, izo_valid_to)
             SELECT izo_cntcode, izo_zip_from, izo_zip_to, izo_zone, ?
             FROM sizo_international_zone WHERE '.$where,
            [$newValidTo, ...$params],
        );
    }

    /**
     * Kopiert Aufschläge (Bedingung $where) mit neuem "gültig bis" ($newValidTo, null = aktueller Stand).
     *
     * @param list<mixed> $params Parameter für $where
     */
    private function copySurcharges(Connection $connection, string $where, array $params, ?string $newValidTo): int
    {
        return (int) $connection->executeStatement(
            'INSERT INTO ssur_surcharge (sur_cntcode, sur_relid, sur_plz, sur_plz_to, sur_type, sur_value, sur_label, sur_valid_to)
             SELECT sur_cntcode, sur_relid, sur_plz, sur_plz_to, sur_type, sur_value, sur_label, ?
             FROM ssur_surcharge WHERE '.$where,
            [$newValidTo, ...$params],
        );
    }

    /**
     * Kopiert Zonen (Bedingung $where) mit neuem "gültig bis" ($newValidTo, null = aktueller Bestand),
     * inklusive Partner (zon_relid) und Produktverweisen (szon_zone_product).
     * Zonen ohne Produkte in einem Rutsch (INSERT … SELECT); Zonen mit Produkten einzeln, weil die
     * Produktverweise die neue Zonen-ID brauchen (betrifft nur den Produktausschluss).
     *
     * @param list<mixed> $params Parameter für $where
     *
     * @return int Anzahl der kopierten Zonen
     */
    private function copyZones(Connection $connection, string $where, array $params, ?string $newValidTo): int
    {
        $hasProducts = 'EXISTS (SELECT 1 FROM szon_zone_product WHERE zzp_zonid = zon_zonid)';

        $count = (int) $connection->executeStatement(
            'INSERT INTO szon_zone (zon_ztyid, zon_cntcode, zon_zip_from, zon_zip_to, zon_valid_from, zon_valid_to, zon_value, zon_relid)
             SELECT zon_ztyid, zon_cntcode, zon_zip_from, zon_zip_to, zon_valid_from, ?, zon_value, zon_relid
             FROM szon_zone
             WHERE '.$where.' AND NOT '.$hasProducts,
            [$newValidTo, ...$params],
        );

        $sources = $connection->fetchAllAssociative('SELECT * FROM szon_zone WHERE '.$where.' AND '.$hasProducts.' ORDER BY zon_zonid', $params);
        foreach ($sources as $source) {
            $connection->insert('szon_zone', [
                'zon_ztyid' => $source['zon_ztyid'],
                'zon_cntcode' => $source['zon_cntcode'],
                'zon_zip_from' => $source['zon_zip_from'],
                'zon_zip_to' => $source['zon_zip_to'],
                'zon_valid_from' => $source['zon_valid_from'],
                'zon_valid_to' => $newValidTo,
                'zon_value' => $source['zon_value'],
                'zon_relid' => $source['zon_relid'],
            ]);
            $connection->executeStatement(
                'INSERT INTO szon_zone_product (zzp_zonid, zzp_prdcode) SELECT ?, zzp_prdcode FROM szon_zone_product WHERE zzp_zonid = ?',
                [(int) $connection->lastInsertId(), (int) $source['zon_zonid']],
            );
            ++$count;
        }

        return $count;
    }
}
