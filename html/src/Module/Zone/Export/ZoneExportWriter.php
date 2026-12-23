<?php

namespace App\Module\Zone\Export;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Schreibt einen Zonen-Download als CSV oder xlsx.
 *
 * CSV wie die bisherigen Dateien: Semikolon, keine Anführungszeichen (nur wenn ein Wert ; oder " enthält),
 * Zeilenende CRLF, Windows-1252 ohne BOM. xlsx: alle Werte als Text (führende Nullen der PLZ bleiben).
 */
final class ZoneExportWriter
{
    public const FORMATS = ['csv', 'xlsx'];

    public function createResponse(ZoneExportInterface $export, ?\DateTimeImmutable $validTo, string $format): Response
    {
        $filename = $export->getFilename($validTo, $format);

        $response = 'xlsx' === $format
            ? new StreamedResponse(fn () => $this->writeXlsx($export, $validTo), 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
            : new StreamedResponse(fn () => $this->writeCsv($export, $validTo), 200, ['Content-Type' => 'text/csv; charset=windows-1252']);

        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    public function writeCsv(ZoneExportInterface $export, ?\DateTimeImmutable $validTo): void
    {
        $out = fopen('php://output', 'w');
        fwrite($out, $this->csvLine($export->getHeader($validTo)));
        foreach ($export->getRows($validTo) as $row) {
            fwrite($out, $this->csvLine($row));
        }
        fclose($out);
    }

    public function writeXlsx(ZoneExportInterface $export, ?\DateTimeImmutable $validTo): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $styled = $export instanceof StyledZoneExportInterface ? $export : null;
        $numericColumns = $styled?->getNumericColumns() ?? [];
        $changedCells = $styled?->getChangedCells($validTo) ?? [];
        $sheet->setTitle($styled?->getSheetTitle() ?? mb_substr(pathinfo($export->getFilename($validTo, 'xlsx'), PATHINFO_FILENAME), 0, 31));

        $header = $export->getHeader($validTo);
        $sheet->fromArray($header, null, 'A1');
        $sheet->getStyle([1, 1, count($header), 1])->getFont()->setBold(true);
        $sheet->freezePane('A2');

        $rowNumber = 2;
        foreach ($export->getRows($validTo) as $row) {
            foreach ($row as $index => $value) {
                if ('' !== $value) {
                    $type = \in_array($index, $numericColumns, true) && is_numeric($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING;
                    $sheet->setCellValueExplicit([$index + 1, $rowNumber], $value, $type);
                }
            }
            // Änderungen gegenüber der vorherigen Version gelb hinterlegen (auch wenn die Zelle jetzt leer ist).
            foreach ($changedCells[$row[0]] ?? [] as $index) {
                $sheet->getStyle([$index + 1, $rowNumber])->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFFFF00');
            }
            ++$rowNumber;
        }
        if (null !== $styled) {
            $sheet->setAutoFilter([1, 1, count($header), $rowNumber - 1]);
        }
        foreach (range(1, count($header)) as $column) {
            $sheet->getColumnDimensionByColumn($column)->setAutoSize(true);
        }

        (new Xlsx($spreadsheet))->save('php://output');
        $spreadsheet->disconnectWorksheets();
    }

    /**
     * @param list<string> $values
     */
    private function csvLine(array $values): string
    {
        $fields = array_map(static function (string $value): string {
            if (strpbrk($value, ";\"\r\n") !== false) {
                $value = '"'.str_replace('"', '""', $value).'"';
            }

            return $value;
        }, $values);

        return mb_convert_encoding(implode(';', $fields), 'Windows-1252', 'UTF-8')."\r\n";
    }
}
