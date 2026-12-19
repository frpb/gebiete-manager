<?php

namespace App\Module\PostalArea\Controller;

use App\Module\PostalArea\Import\PostalAreaImporter;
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
 * Upload der PLZ-Flächen (GeoJSON, .gz oder .zip) aus der Administration, danach derselbe Import wie
 * app:postal-area:import: Die Flächen des Landes werden in einer Transaktion ersetzt; bei einem Fehler
 * bleibt der alte Stand. Die Datei wird nach dem Import gelöscht (sie kann mehrere 10 MB groß sein).
 */
#[IsGranted(ZoneController::EDIT_ROLE)]
final class PostalAreaImportController extends AbstractController
{
    private const EXTENSIONS = ['geojson', 'json', 'gz', 'zip'];

    public function __construct(
        private readonly PostalAreaImporter $importer,
        #[Autowire('%kernel.project_dir%/var/import/postal-areas')]
        private readonly string $importDir,
    ) {
    }

    #[Route('/map/import', name: 'app_postal_area_import', methods: ['POST'])]
    public function import(Request $request): RedirectResponse
    {
        $back = $this->redirectToRoute('app_administration');
        $limit = self::uploadLimit();
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Die Sitzung ist abgelaufen oder die Datei war zu groß (höchstens '.$limit.'). Bitte erneut versuchen.');

            return $back;
        }

        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile) {
            $this->addFlash('danger', 'Bitte eine Datei auswählen (höchstens '.$limit.').');

            return $back;
        }
        if (!$file->isValid()) {
            $this->addFlash('danger', 'Hochladen fehlgeschlagen: '.$file->getErrorMessage());

            return $back;
        }
        $extension = strtolower($file->getClientOriginalExtension());
        if (!\in_array($extension, self::EXTENSIONS, true)) {
            $this->addFlash('danger', sprintf('„%s“ ist keine .geojson-, .json-, .gz- oder .zip-Datei.', $file->getClientOriginalName()));

            return $back;
        }

        $country = strtoupper(trim((string) $request->request->get('country', 'DE')));
        $dryRun = $request->request->getBoolean('dryRun');
        $source = trim((string) $request->request->get('source', ''));
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', pathinfo($file->getClientOriginalName(), \PATHINFO_FILENAME)) ?: 'plz_flaechen';
        $source = '' !== $source ? mb_substr($source, 0, 100) : mb_substr(preg_replace('/\.(geo)?json$/i', '', $name) ?? $name, 0, 100);
        $stored = $file->move($this->importDir, sprintf('%s.%s', mb_substr($name, 0, 60), $extension));

        @set_time_limit(600);
        try {
            $result = $this->importer->import($stored->getPathname(), $country, PostalAreaImporter::DEFAULT_TOLERANCE, $dryRun, null, $source);
        } catch (\RuntimeException|\JsonException|DbalException $exception) {
            $this->addFlash('danger', sprintf('Import abgebrochen: %s Es wurde nichts geändert.', $exception->getMessage()));

            return $back;
        } finally {
            @unlink($stored->getPathname());
        }

        $this->addFlash('success', $dryRun
            ? sprintf('Probelauf ohne Fehler: %s PLZ-Flächen für %s aus %s (%s übersprungen). Es wurde nichts geändert.',
                number_format($result['postalCodes'], 0, ',', '.'), $result['country'], $result['source'], number_format($result['skipped'], 0, ',', '.'))
            : sprintf('PLZ-Flächen für %s importiert: %s PLZ aus %s (%s übersprungen), vorher %s.',
                $result['country'], number_format($result['postalCodes'], 0, ',', '.'), $result['source'],
                number_format($result['skipped'], 0, ',', '.'), number_format($result['deleted'], 0, ',', '.')));

        return $back;
    }

    /** Kleinere der beiden PHP-Grenzen, z. B. "50M". */
    public static function uploadLimit(): string
    {
        $bytes = static function (string $value): int {
            $value = trim($value);
            $number = (int) $value;

            return match (strtoupper(substr($value, -1))) {
                'G' => $number << 30,
                'M' => $number << 20,
                'K' => $number << 10,
                default => $number,
            };
        };
        $limit = min($bytes((string) ini_get('upload_max_filesize')), $bytes((string) ini_get('post_max_size')));

        return sprintf('%d MB', intdiv($limit, 1 << 20));
    }
}
