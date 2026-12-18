<?php

namespace App\Module\Zone\Controller;

use App\Module\Zone\Export\ZoneExportRegistry;
use App\Module\Zone\Export\ZoneExportWriter;
use App\Module\Zone\Service\ZoneVersionService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Downloads einer Zonen-Version, z. B. /zones/download/vtl/01012027/csv oder …/aktuell/xlsx.
 */
#[IsGranted(ZoneController::EDIT_ROLE)]
final class ZoneExportController extends AbstractController
{
    public const CURRENT = 'aktuell';

    #[Route(
        '/zones/download/{export}/{version}/{format}',
        name: 'app_zone_export',
        requirements: ['export' => '[a-z0-9-]+', 'version' => '\d{8}|'.self::CURRENT, 'format' => 'csv|xlsx'],
        methods: ['GET'],
    )]
    public function download(string $export, string $version, string $format, ZoneExportRegistry $exports, ZoneExportWriter $writer, ZoneVersionService $versions): Response
    {
        $zoneExport = $exports->get($export) ?? throw $this->createNotFoundException('Diesen Download gibt es nicht.');

        $validTo = null;
        if (self::CURRENT !== $version) {
            $validTo = \DateTimeImmutable::createFromFormat('!dmY', $version);
            if (false === $validTo || $validTo->format('dmY') !== $version || !$versions->versionExists($validTo)) {
                throw $this->createNotFoundException('Diese Version gibt es nicht.');
            }
        }

        return $writer->createResponse($zoneExport, $validTo, $format);
    }
}
