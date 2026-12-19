<?php

namespace App\Module\Backup\Controller;

use App\Module\Backup\Service\DatabaseBackup;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Administration: Sicherung des Datenbestands herunterladen und eine Sicherung einspielen.
 * Herunterladen dürfen alle angemeldeten Benutzer (Knopf auf dem Dashboard), Einspielen nur Administratoren.
 * Benutzer, Passwort-Hashes und Rollen sind nie enthalten und werden beim Einspielen nie überschrieben
 * (siehe DatabaseBackup::EXCLUDED_TABLES).
 */
final class BackupController extends AbstractController
{
    public const MAX_SIZE = 40 * 1024 * 1024;

    public function __construct(
        private readonly DatabaseBackup $backup,
        #[Autowire('%kernel.project_dir%/var/backup')]
        private readonly string $backupDir,
    ) {
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/backup/download', name: 'app_backup_download', methods: ['POST'])]
    public function download(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Die Sitzung ist abgelaufen. Bitte die Seite neu laden.');

            return $this->redirectToRoute($this->isGranted('ROLE_ADMIN') ? 'app_administration' : 'app_dashboard');
        }

        $filename = $this->backup->filename();
        $response = new StreamedResponse(function (): void {
            @set_time_limit(0);
            $gzip = deflate_init(\ZLIB_ENCODING_GZIP, ['level' => 6]);
            $this->backup->dump(static function (string $chunk) use ($gzip): void {
                echo deflate_add($gzip, $chunk, \ZLIB_NO_FLUSH);
                flush();
            });
            echo deflate_add($gzip, '', \ZLIB_FINISH);
        });
        $response->headers->set('Content-Type', 'application/gzip');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/backup/restore', name: 'app_backup_restore', methods: ['POST'])]
    public function restore(Request $request): RedirectResponse
    {
        $back = $this->redirectToRoute('app_administration');
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Die Sitzung ist abgelaufen. Bitte die Seite neu laden und erneut hochladen.');

            return $back;
        }

        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile) {
            // Auch bei Dateien über post_max_size kommt hier nichts an.
            $this->addFlash('danger', 'Bitte eine Sicherungsdatei auswählen (.sql oder .sql.gz, höchstens 40 MB).');

            return $back;
        }
        if (!$file->isValid()) {
            $this->addFlash('danger', 'Hochladen fehlgeschlagen: '.$file->getErrorMessage());

            return $back;
        }
        $name = strtolower($file->getClientOriginalName());
        if (!str_ends_with($name, '.sql') && !str_ends_with($name, '.sql.gz') && !str_ends_with($name, '.gz')) {
            $this->addFlash('danger', sprintf('„%s“ ist keine .sql- oder .sql.gz-Datei.', $file->getClientOriginalName()));

            return $back;
        }
        if ($file->getSize() > self::MAX_SIZE) {
            $this->addFlash('danger', 'Die Datei ist größer als 40 MB. Bitte die Sicherung als .sql.gz hochladen.');

            return $back;
        }

        $stored = $file->move($this->backupDir, sprintf('upload_%s_%s', date('Ymd_His'), preg_replace('/[^A-Za-z0-9._-]+/', '_', $file->getClientOriginalName())));
        $dryRun = $request->request->getBoolean('dryRun');
        @set_time_limit(0);
        try {
            if ($dryRun) {
                $info = $this->backup->inspect($stored->getPathname());
                $this->addFlash('success', sprintf('Prüfung ohne Fehler: %d Tabellen, %s Anweisungen (%s). Es wurde nichts geändert.%s',
                    \count($info['tables']), number_format($info['statements'], 0, ',', '.'), 'osl' === $info['format'] ? 'OSL-Sicherung' : 'mysqldump',
                    $info['skipped'] ? sprintf(' Übersprungen werden: %s (Zugangsdaten u. Ä. bleiben unverändert).', implode(', ', $info['skipped'])) : ''));
            } else {
                $result = $this->backup->restore($stored->getPathname());
                $this->addFlash('success', sprintf('Sicherung eingespielt: %d Tabellen, %s Anweisungen. Benutzer und Passwörter wurden nicht verändert. Der vorherige Stand wurde als %s gesichert.',
                    $result['tables'], number_format($result['statements'], 0, ',', '.'), $result['safetyBackup']));
            }
        } catch (\Throwable $exception) {
            $this->addFlash('danger', ($dryRun ? 'Prüfung fehlgeschlagen: ' : 'Einspielen fehlgeschlagen: ').$exception->getMessage());
        } finally {
            @unlink($stored->getPathname());
        }

        return $back;
    }
}
