<?php

namespace App\Module\PostalZone\Command;

use App\Module\PostalZone\Service\PostalZoneDistance;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Alle fehlenden Entfernungen der PLZ-Zuordnung bei der Distance-API abfragen (für viele Strecken auf einmal,
 * z. B. im Container: php bin/console app:postal-zone:distance --country=DE).
 */
#[AsCommand(name: 'app:postal-zone:distance', description: 'Fragt fehlende Entfernungen der PLZ-Zuordnung bei der Distance-API ab.')]
final class PostalZoneDistanceCommand extends Command
{
    public function __construct(private readonly PostalZoneDistance $distance)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('country', null, InputOption::VALUE_REQUIRED, 'Nur dieses Land (z. B. DE)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Höchstens so viele Abfragen')
            ->addOption('delay', null, InputOption::VALUE_REQUIRED, 'Pause zwischen den Abfragen in Millisekunden', '0')
            ->addOption('refresh', null, InputOption::VALUE_NONE, 'Auch bereits gespeicherte Strecken neu abfragen');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $country = $input->getOption('country') ? strtoupper((string) $input->getOption('country')) : null;
        $status = $this->distance->status($country);
        $io->writeln(sprintf('Strecken: %d, gespeichert: %d, fehlend: %d, ohne Partneradresse: %d', $status['routes'], $status['cached'], $status['missing'], $status['withoutOrigin']));

        $bar = $io->createProgressBar($input->getOption('refresh') ? $status['routes'] : $status['missing']);
        $result = $this->distance->fetch(
            $country,
            null !== $input->getOption('limit') ? (int) $input->getOption('limit') : null,
            null,
            $input->getOption('refresh') ? new \DateTimeImmutable() : null,
            (int) $input->getOption('delay'),
            static fn () => $bar->advance(),
        );
        $bar->finish();
        $io->newLine(2);

        $io->writeln(sprintf('Abgefragt: %d, ohne Entfernung: %d, noch offen: %d, Zeilen aktualisiert: %d', $result['fetched'], $result['failed'], $result['remaining'], $result['updated']));
        foreach ($result['examples'] as $example) {
            $io->writeln('  '.$example);
        }
        if (null !== $result['error']) {
            $io->error($result['error']);

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
