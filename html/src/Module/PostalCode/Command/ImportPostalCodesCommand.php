<?php

namespace App\Module\PostalCode\Command;

use App\Module\PostalCode\Import\PostalCodeImporter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Beispiel: php bin/console app:postal-code:import var/DFBASIC_2026_m10.txt
 *           php bin/console app:postal-code:import var/DFBASIC_2026_m10.txt --dry-run
 *           php bin/console app:postal-code:import var/<datei>.txt --country=AT   (ersetzt nur die PLZ von AT)
 */
#[AsCommand(name: 'app:postal-code:import', description: 'Imports a DFBASIC postal code file and replaces the postal codes of one country (default DE).')]
final class ImportPostalCodesCommand extends Command
{
    public function __construct(private readonly PostalCodeImporter $importer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED, 'Path to the DFBASIC file, e.g. var/DFBASIC_2026_m10.txt')
            ->addOption('country', 'c', InputOption::VALUE_REQUIRED, 'Country of the postal codes (ISO code from the country list); only this country is replaced', 'DE')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only read and check the file, change nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $file = (string) $input->getArgument('file');
        $dryRun = (bool) $input->getOption('dry-run');
        $country = strtoupper((string) $input->getOption('country'));

        if (!is_file($file)) {
            $io->error(sprintf('Datei nicht gefunden: %s', $file));

            return Command::INVALID;
        }

        $io->title(sprintf('Import Postleitzahlen %s: %s (%.1f MB)%s', $country, basename($file), filesize($file) / 1048576, $dryRun ? ' – Probelauf' : ''));
        $progress = $io->createProgressBar();
        $progress->setFormat(' %current% Zeilen [%bar%] %elapsed:6s% %memory:6s%');
        $started = microtime(true);

        try {
            $result = $this->importer->import($file, $dryRun, static fn (int $rows) => $progress->setProgress($rows), $country);
        } catch (\RuntimeException $exception) {
            $progress->clear();
            $io->error([$exception->getMessage(), 'Es wurde nichts geändert.']);

            return Command::FAILURE;
        }
        $progress->finish();
        $io->newLine(2);

        $io->success(sprintf(
            '%s %d Zeilen (%d verschiedene PLZ, Land %s) aus %s in %.1f s.%s',
            $dryRun ? 'Probelauf ohne Fehler:' : 'Importiert:',
            $result['rows'],
            $result['postalCodes'],
            $result['country'],
            $result['source'],
            microtime(true) - $started,
            $dryRun ? '' : sprintf(' Vorheriger Bestand von %s ersetzt (%d Zeilen).', $result['country'], $result['deleted']),
        ));

        return Command::SUCCESS;
    }
}
