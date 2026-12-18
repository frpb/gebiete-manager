<?php

namespace App\Module\PostalArea\Command;

use App\Module\PostalArea\Import\PostalAreaImporter;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Beispiel: php bin/console app:postal-area:import var/import/postleitzahlen.geojson
 *           php bin/console app:postal-area:import var/import/plz.zip --dry-run
 *           php bin/console app:postal-area:import --export=var/import/plz_flaechen_DE.geojson.gz
 *             (schreibt die vereinfachten Flächen aus der Tabelle als kleine Datei, z. B. zum Hochladen in einer
 *              anderen Umgebung über das Dashboard)
 */
#[AsCommand(name: 'app:postal-area:import', description: 'Imports postal code areas (GeoJSON, .gz or .zip) and replaces the areas of one country (default DE).')]
final class ImportPostalAreasCommand extends Command
{
    public function __construct(
        private readonly PostalAreaImporter $importer,
        private readonly Connection $connection,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::OPTIONAL, 'GeoJSON file (.geojson/.json, .gz or .zip)')
            ->addOption('country', 'c', InputOption::VALUE_REQUIRED, 'Country of the postal codes; only this country is replaced', 'DE')
            ->addOption('tolerance', 't', InputOption::VALUE_REQUIRED, 'Simplification tolerance in degrees', (string) PostalAreaImporter::DEFAULT_TOLERANCE)
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Source label stored with the areas (default: file name)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only read and check the file, change nothing')
            ->addOption('export', null, InputOption::VALUE_REQUIRED, 'Write the stored areas of the country as compact GeoJSON (.geojson or .geojson.gz) instead of importing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $country = strtoupper((string) $input->getOption('country'));

        if (null !== $input->getOption('export')) {
            return $this->export((string) $input->getOption('export'), $country, $io);
        }

        $file = (string) $input->getArgument('file');
        if ('' === $file || !is_file($file)) {
            $io->error(sprintf('Datei nicht gefunden: %s', $file));

            return Command::INVALID;
        }
        $dryRun = (bool) $input->getOption('dry-run');
        $io->title(sprintf('Import PLZ-Flächen %s: %s (%.1f MB)%s', $country, basename($file), filesize($file) / 1048576, $dryRun ? ' – Probelauf' : ''));
        $progress = $io->createProgressBar();
        $progress->setFormat(' %current% Flächen [%bar%] %elapsed:6s% %memory:6s%');
        $started = microtime(true);

        try {
            $result = $this->importer->import($file, $country, (float) $input->getOption('tolerance'), $dryRun,
                static fn (int $features) => $progress->setProgress($features), $input->getOption('source'));
        } catch (\RuntimeException $exception) {
            $progress->clear();
            $io->error([$exception->getMessage(), 'Es wurde nichts geändert.']);

            return Command::FAILURE;
        }
        $progress->finish();
        $io->newLine(2);
        $io->success(sprintf('%s %d PLZ-Flächen (%d Features, %d übersprungen, %s Punkte) für %s aus %s in %.1f s.%s',
            $dryRun ? 'Probelauf ohne Fehler:' : 'Importiert:', $result['postalCodes'], $result['features'], $result['skipped'],
            number_format($result['points'], 0, ',', '.'), $result['country'], $result['source'], microtime(true) - $started,
            $dryRun ? '' : sprintf(' Vorheriger Bestand ersetzt (%d PLZ).', $result['deleted'])));

        return Command::SUCCESS;
    }

    private function export(string $target, string $country, SymfonyStyle $io): int
    {
        $handle = @fopen((str_ends_with(strtolower($target), '.gz') ? 'compress.zlib://' : '').$target, 'wb');
        if (false === $handle) {
            $io->error(sprintf('Datei kann nicht geschrieben werden: %s', $target));

            return Command::FAILURE;
        }
        fwrite($handle, '{"type":"FeatureCollection","features":[');
        $count = 0;
        foreach ($this->connection->iterateAssociative(
            'SELECT gpa_plz, gpa_geometry FROM sgeo_postal_area WHERE gpa_cntcode = ? ORDER BY gpa_plz', [$country]
        ) as $row) {
            fwrite($handle, ($count++ > 0 ? ",\n" : "\n").'{"type":"Feature","properties":{"postcode":'.json_encode((string) $row['gpa_plz']).'},"geometry":'.$row['gpa_geometry'].'}');
        }
        fwrite($handle, "\n]}\n");
        fclose($handle);
        if (0 === $count) {
            $io->warning(sprintf('Keine PLZ-Flächen für %s in der Tabelle.', $country));

            return Command::FAILURE;
        }
        $io->success(sprintf('%d PLZ-Flächen für %s geschrieben: %s (%.1f MB).', $count, $country, $target, filesize($target) / 1048576));

        return Command::SUCCESS;
    }
}
