<?php

namespace App\Module\PostalCode\Command;

use Doctrine\DBAL\Connection;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Übernimmt die Bezeichnung je PLZ aus einer vtl-Datei (Spalten Kennung, Bezeichnung) für den Download "vtl".
 * Ersetzt die bisherigen deutschen Bezeichnungen; alles in einer Transaktion.
 */
#[AsCommand(name: 'app:postal-code:import-labels', description: 'Importiert die Bezeichnungen je PLZ aus einer vtl_….xlsx')]
final class ImportPostalCodeLabelsCommand extends Command
{
    private const COUNTRY = 'DE';

    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('file', InputArgument::REQUIRED, 'Pfad zur xlsx-Datei');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $file = (string) $input->getArgument('file');
        if (!is_file($file)) {
            $io->error(sprintf('Die Datei "%s" gibt es nicht.', $file));

            return Command::FAILURE;
        }

        $reader = IOFactory::createReaderForFile($file);
        $reader->setReadDataOnly(true);
        $sheet = $reader->load($file)->getActiveSheet();
        if ('Kennung' !== $sheet->getCell('A1')->getValue() || 'Bezeichnung' !== $sheet->getCell('B1')->getValue()) {
            $io->error('Die ersten beiden Spalten müssen "Kennung" und "Bezeichnung" heißen.');

            return Command::FAILURE;
        }

        $labels = [];
        foreach ($sheet->rangeToArray('A2:B'.$sheet->getHighestDataRow(), null, false, false) as [$plz, $label]) {
            $plz = trim((string) $plz);
            $label = trim((string) $label);
            if ('' !== $plz && '' !== $label) {
                $labels[str_pad($plz, 5, '0', \STR_PAD_LEFT)] = mb_substr($label, 0, 100);
            }
        }
        if ([] === $labels) {
            $io->error('Die Datei enthält keine Bezeichnungen. Es wurde nichts geändert.');

            return Command::FAILURE;
        }

        $this->connection->transactional(static function (Connection $connection) use ($labels): void {
            $connection->executeStatement('DELETE FROM spst_postal_code_label WHERE pcl_cntcode = ?', [self::COUNTRY]);
            foreach (array_chunk($labels, 500, true) as $chunk) {
                $params = [];
                foreach ($chunk as $plz => $label) {
                    array_push($params, self::COUNTRY, (string) $plz, $label);
                }
                $connection->executeStatement(
                    'INSERT INTO spst_postal_code_label (pcl_cntcode, pcl_plz, pcl_label) VALUES '.implode(', ', array_fill(0, \count($chunk), '(?, ?, ?)')),
                    $params,
                );
            }
        });
        $io->success(sprintf('%d Bezeichnungen importiert.', \count($labels)));

        return Command::SUCCESS;
    }
}
