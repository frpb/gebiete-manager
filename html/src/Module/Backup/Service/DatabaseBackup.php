<?php

namespace App\Module\Backup\Service;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Sicherung und Wiederherstellung des Datenbestands als SQL-Datei – ohne Zugangsdaten.
 *
 * Format: je Tabelle DROP TABLE / CREATE TABLE und INSERTs zu je bis zu 500 Zeilen. Jede Anweisung endet mit ";"
 * am Zeilenende; Zeilenumbrüche in Werten werden von quote() als \n maskiert. Dadurch lässt sich die Datei beim
 * Einspielen zeilenweise zerlegen. Dieselbe Zerlegung passt auch auf Dateien von mysqldump.
 *
 * Nicht gesichert und beim Einspielen immer übersprungen werden die Tabellen in EXCLUDED_TABLES: Benutzer,
 * Passwort-Hashes und Rollen (Zugangsdaten bleiben im jeweiligen System), die Messenger-Warteschlange und der
 * Migrationsstand. Das gilt auch für ältere Sicherungen und mysqldump-Dateien, die diese Tabellen noch enthalten.
 *
 * Wiederherstellen ersetzt alle übrigen Tabellen, die in der Datei stehen. MySQL kann DDL nicht zurückrollen;
 * deshalb sichert restore() vorher automatisch den aktuellen Stand nach var/backup.
 */
final class DatabaseBackup
{
    public const HEADER = '-- OSL-Datenbanksicherung';
    public const FOOTER = '-- Ende der Sicherung';
    private const ROWS_PER_INSERT = 500;
    private const ROWS_PER_FETCH = 5000;

    /** Tabellen, die nie in einer Sicherung landen und beim Einspielen nie angefasst werden. */
    public const EXCLUDED_TABLES = [
        'ausr_user',                    // Benutzer mit Passwort-Hashes
        'ausr_user_role',               // Rollenzuordnung der Benutzer
        'ausr_role',                    // Rollen
        'sapp_setting',                 // Einstellungen mit Zugangsdaten (z. B. Token der Distance-API)
        'messenger_messages',           // Warteschlange (kann Mails o. Ä. enthalten)
        'doctrine_migration_versions',  // Migrationsstand gehört zum jeweiligen System
    ];

    // Anweisungen, die sich auf genau eine Tabelle beziehen, auch die mysqldump-Varianten
    // LOCK TABLES und bedingte Kommentare wie "/*!40000 ALTER TABLE `x` DISABLE KEYS".
    private const TABLE_STATEMENT = '/^(?:\/\*!\d+\s+)?(?:DROP\s+TABLE(?:\s+IF\s+EXISTS)?|CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|INSERT(?:\s+IGNORE)?\s+INTO|REPLACE\s+INTO|LOCK\s+TABLES|ALTER\s+TABLE|TRUNCATE(?:\s+TABLE)?|DELETE\s+FROM|UPDATE)\s+`?([A-Za-z0-9_$]+)`?/i';

    public function __construct(
        private readonly Connection $connection,
        #[Autowire('%kernel.project_dir%/var/backup')]
        private readonly string $backupDir,
    ) {
    }

    /** Vorgeschlagener Dateiname, z. B. osl_sicherung_2026-12-16_1730.sql.gz */
    public function filename(?\DateTimeInterface $at = null): string
    {
        return sprintf('osl_sicherung_%s.sql.gz', ($at ?? new \DateTimeImmutable())->format('Y-m-d_Hi'));
    }

    /**
     * Schreibt die komplette Sicherung über $write (bekommt Textstücke). Liefert Tabellen- und Zeilenzahl.
     *
     * @param callable(string): void $write
     *
     * @return array{tables: int, rows: int}
     */
    public function dump(callable $write): array
    {
        $tables = array_values(array_filter(
            $this->connection->fetchFirstColumn("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'"),
            static fn ($table): bool => !self::isExcludedTable((string) $table),
        ));
        $database = (string) $this->connection->fetchOne('SELECT DATABASE()');

        $write(self::HEADER."\n");
        $write(sprintf("-- Datenbank: %s, erstellt: %s, Tabellen: %d\n", $database, date('d.m.Y H:i:s'), \count($tables)));
        $write(sprintf("-- Ohne Zugangsdaten; nicht enthalten: %s\n", implode(', ', self::EXCLUDED_TABLES)));
        $write("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n");

        // Ein Lesestand für alle Tabellen, auch wenn währenddessen jemand bearbeitet.
        $this->connection->executeStatement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->connection->executeStatement('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        $total = 0;
        try {
            foreach ($tables as $table) {
                $total += $this->dumpTable((string) $table, $write);
            }
        } finally {
            $this->connection->executeStatement('COMMIT');
        }

        $write("SET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n");
        $write(self::FOOTER."\n");

        return ['tables' => \count($tables), 'rows' => $total];
    }

    /** Sicherung als .sql.gz-Datei unter var/backup; liefert den Pfad. */
    public function dumpToFile(string $prefix = 'osl_sicherung'): string
    {
        if (!is_dir($this->backupDir) && !mkdir($this->backupDir, 0777, true) && !is_dir($this->backupDir)) {
            throw new \RuntimeException('Der Ordner var/backup kann nicht angelegt werden.');
        }
        $path = sprintf('%s/%s_%s.sql.gz', $this->backupDir, $prefix, date('Ymd_His'));
        $handle = gzopen($path, 'wb6');
        if (false === $handle) {
            throw new \RuntimeException('Die Sicherungsdatei kann nicht geschrieben werden.');
        }
        try {
            $this->dump(static function (string $chunk) use ($handle): void { gzwrite($handle, $chunk); });
        } catch (\Throwable $exception) {
            gzclose($handle);
            @unlink($path);
            throw $exception;
        }
        gzclose($handle);

        return $path;
    }

    /**
     * Prüft eine Sicherungsdatei (.sql oder .sql.gz) ohne etwas zu ändern: Kopfzeile, vollständiges Ende, Anweisungen.
     *
     * Tabellen aus EXCLUDED_TABLES zählen nicht mit, sie stehen in "skipped".
     *
     * @return array{statements: int, tables: list<string>, skipped: list<string>, format: string}
     */
    public function inspect(string $path): array
    {
        $first = null;
        $last = '';
        $tables = [];
        $skipped = [];
        $statements = 0;
        foreach ($this->statements($path, $first, $last) as $statement) {
            $table = self::statementTable($statement);
            if (null !== $table && self::isExcludedTable($table)) {
                $skipped[$table] = true;
                continue;
            }
            ++$statements;
            if (preg_match('/^CREATE TABLE `([^`]+)`/i', $statement, $match)) {
                $tables[] = $match[1];
            }
        }

        if (str_starts_with((string) $first, self::HEADER)) {
            $format = 'osl';
            $complete = self::FOOTER === $last;
        } elseif (preg_match('/^-- (MySQL|MariaDB) dump/i', (string) $first)) {
            $format = 'mysqldump';
            $complete = str_starts_with($last, '-- Dump completed');
        } else {
            throw new \RuntimeException('Die Datei ist keine Datenbanksicherung (unbekannte erste Zeile).');
        }
        if (!$complete) {
            throw new \RuntimeException('Die Sicherung ist unvollständig (das Dateiende fehlt).');
        }
        if (!$tables) {
            throw new \RuntimeException('Die Sicherung enthält keine Tabellen.');
        }

        return ['statements' => $statements, 'tables' => $tables, 'skipped' => array_keys($skipped), 'format' => $format];
    }

    public static function isExcludedTable(string $table): bool
    {
        return \in_array(strtolower($table), self::EXCLUDED_TABLES, true);
    }

    /** Tabelle, auf die sich eine Anweisung bezieht, oder null (z. B. SET, UNLOCK TABLES). */
    private static function statementTable(string $statement): ?string
    {
        return preg_match(self::TABLE_STATEMENT, ltrim($statement), $match) ? $match[1] : null;
    }

    /**
     * Spielt eine geprüfte Sicherung ein (ohne die Tabellen aus EXCLUDED_TABLES). Vorher wird der aktuelle Stand
     * nach var/backup gesichert.
     *
     * @return array{statements: int, tables: int, safetyBackup: string}
     */
    public function restore(string $path): array
    {
        try {
            $info = $this->inspect($path);
        } catch (\RuntimeException $exception) {
            throw new \RuntimeException($exception->getMessage().' Es wurde nichts geändert.', 0, $exception);
        }
        $safety = $this->dumpToFile('vor_wiederherstellung');

        $count = 0;
        $first = $last = null;
        $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach ($this->statements($path, $first, $last) as $statement) {
                // Zugangsdaten, Warteschlange und Migrationsstand des Zielsystems bleiben unangetastet.
                $table = self::statementTable($statement);
                if (null !== $table && self::isExcludedTable($table)) {
                    continue;
                }
                $this->connection->executeStatement($statement);
                ++$count;
            }
        } catch (\Throwable $exception) {
            throw new \RuntimeException(sprintf('Einspielen nach %d Anweisungen abgebrochen (%s). Der vorherige Stand liegt in %s.',
                $count, $exception->getMessage(), basename($safety)), 0, $exception);
        } finally {
            $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        }

        return ['statements' => $count, 'tables' => \count($info['tables']), 'safetyBackup' => basename($safety)];
    }

    /** @param callable(string): void $write */
    private function dumpTable(string $table, callable $write): int
    {
        $quoted = $this->connection->quoteSingleIdentifier($table);
        $create = (string) $this->connection->fetchAssociative('SHOW CREATE TABLE '.$quoted)['Create Table'];
        $write(sprintf("\n-- Tabelle %s\nDROP TABLE IF EXISTS %s;\n%s;\n", $table, $quoted, $create));

        $columns = array_column($this->connection->fetchAllAssociative('SHOW COLUMNS FROM '.$quoted), 'Field');
        $primary = array_column($this->connection->fetchAllAssociative("SHOW KEYS FROM {$quoted} WHERE Key_name = 'PRIMARY'"), 'Column_name');
        $columnList = implode(', ', array_map($this->connection->quoteSingleIdentifier(...), $columns));
        $order = $primary ? ' ORDER BY '.implode(', ', array_map($this->connection->quoteSingleIdentifier(...), $primary)) : '';

        $rows = 0;
        $offset = 0;
        do {
            // Ohne Primärschlüssel ist LIMIT/OFFSET nicht stabil – dann alles auf einmal.
            $sql = "SELECT {$columnList} FROM {$quoted}{$order}".($primary ? sprintf(' LIMIT %d OFFSET %d', self::ROWS_PER_FETCH, $offset) : '');
            $chunk = $this->connection->fetchAllNumeric($sql);
            foreach (array_chunk($chunk, self::ROWS_PER_INSERT) as $batch) {
                $values = [];
                foreach ($batch as $row) {
                    $values[] = '('.implode(',', array_map(fn ($value) => null === $value ? 'NULL' : $this->connection->quote((string) $value), $row)).')';
                }
                $write(sprintf("INSERT INTO %s (%s) VALUES %s;\n", $quoted, $columnList, implode(',', $values)));
            }
            $rows += \count($chunk);
            $offset += self::ROWS_PER_FETCH;
        } while ($primary && \count($chunk) === self::ROWS_PER_FETCH);

        return $rows;
    }

    /**
     * Zerlegt die Datei in Anweisungen: Zeilen sammeln, bis eine mit ";" endet. Kommentarzeilen (--) und
     * Leerzeilen werden übersprungen; erste und letzte nicht leere Zeile gehen für die Prüfung an den Aufrufer.
     *
     * @return \Generator<int, string>
     */
    private function statements(string $path, ?string &$first, ?string &$last): \Generator
    {
        $handle = gzopen($path, 'rb'); // liest .gz und unkomprimierte Dateien
        if (false === $handle) {
            throw new \RuntimeException('Die Datei kann nicht gelesen werden.');
        }
        try {
            $buffer = '';
            while (false !== ($line = gzgets($handle))) {
                $trimmed = rtrim($line, "\r\n");
                if ('' === trim($trimmed)) {
                    continue;
                }
                $first ??= ltrim($trimmed, "\xEF\xBB\xBF");
                $last = $trimmed;
                if ('' === $buffer && str_starts_with($trimmed, '--')) {
                    continue;
                }
                $buffer .= ('' === $buffer ? '' : "\n").$trimmed;
                if (str_ends_with(rtrim($trimmed), ';')) {
                    yield rtrim(rtrim($buffer), ';');
                    $buffer = '';
                }
            }
            if ('' !== trim($buffer)) {
                throw new \RuntimeException('Die Datei endet mitten in einer Anweisung.');
            }
        } finally {
            gzclose($handle);
        }
    }
}
