<?php

namespace App\Module\PostalCode\Controller;

use App\Module\PostalCode\Import\PostalCodeImporter;
use App\Module\Zone\Controller\ZoneController;
use Doctrine\DBAL\Exception as DbalException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Upload der Post-Rohdatei (DFBASIC_<Jahr>_m<Monat>.txt) aus der Administration, danach derselbe Import wie
 * app:postal-code:import: Der Bestand des gewählten Landes wird in einer Transaktion ersetzt; bei einem Fehler
 * bleibt der alte Stand erhalten. Die hochgeladene Datei bleibt unter var/import/postal-codes liegen.
 *
 * Die PLZ-Zuordnung wird nicht automatisch angepasst ("Daten holen" dort von Hand).
 */
#[IsGranted(ZoneController::EDIT_ROLE)]
final class PostalCodeImportController extends AbstractController
{
    public const MAX_SIZE = 40 * 1024 * 1024;

    public function __construct(
        private readonly PostalCodeImporter $importer,
        #[Autowire('%kernel.project_dir%/var/import/postal-codes')]
        private readonly string $importDir,
    ) {
    }

    #[Route('/postal-codes/import', name: 'app_postal_code_import', methods: ['POST'])]
    public function import(Request $request): RedirectResponse
    {
        $back = $this->redirectToRoute('app_administration');
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Die Sitzung ist abgelaufen. Bitte die Seite neu laden und erneut hochladen.');

            return $back;
        }

        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile) {
            // Auch wenn die Datei größer als post_max_size ist, kommt hier nichts an.
            $this->addFlash('danger', 'Bitte eine Datei auswählen (höchstens 40 MB).');

            return $back;
        }
        if (!$file->isValid()) {
            $this->addFlash('danger', 'Hochladen fehlgeschlagen: '.$file->getErrorMessage());

            return $back;
        }
        $extension = strtolower($file->getClientOriginalExtension());
        if (!\in_array($extension, ['txt', 'csv'], true)) {
            $this->addFlash('danger', sprintf('„%s“ ist keine .txt- oder .csv-Datei.', $file->getClientOriginalName()));

            return $back;
        }
        if ($file->getSize() > self::MAX_SIZE) {
            $this->addFlash('danger', 'Die Datei ist größer als 40 MB.');

            return $back;
        }

        $country = strtoupper(trim((string) $request->request->get('country', 'DE')));
        $dryRun = $request->request->getBoolean('dryRun');

        // Der Dateiname wird als Quelle (Stand) gespeichert, z. B. DFBASIC_2026_m11 – daher Originalnamen behalten.
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', pathinfo($file->getClientOriginalName(), \PATHINFO_FILENAME)) ?: 'postleitzahlen';
        $stored = $file->move($this->importDir, sprintf('%s.%s', mb_substr($name, 0, 40), $extension));

        @set_time_limit(600);
        try {
            $result = $this->importer->import($stored->getPathname(), $dryRun, null, $country);
        } catch (\RuntimeException|DbalException $exception) {
            @unlink($stored->getPathname());
            $this->addFlash('danger', sprintf('Import abgebrochen: %s Es wurde nichts geändert.', $exception->getMessage()));

            return $back;
        }
        // Aufbewahrt wird nur die zuletzt erfolgreich importierte Datei je Name, Probeläufe nicht.
        $dryRun && @unlink($stored->getPathname());

        $this->addFlash('success', $dryRun
            ? sprintf('Probelauf ohne Fehler: %s Zeilen (%s verschiedene PLZ) für %s in %s. Es wurde nichts geändert.',
                number_format($result['rows'], 0, ',', '.'), number_format($result['postalCodes'], 0, ',', '.'), $result['country'], $result['source'])
            : sprintf('Postleitzahlen für %s importiert: %s Zeilen (%s verschiedene PLZ) aus %s, vorher %s Zeilen. Die PLZ-Zuordnung bei Bedarf mit „Daten holen“ aktualisieren.',
                $result['country'], number_format($result['rows'], 0, ',', '.'), number_format($result['postalCodes'], 0, ',', '.'), $result['source'], number_format($result['deleted'], 0, ',', '.')));

        return $back;
    }
}
