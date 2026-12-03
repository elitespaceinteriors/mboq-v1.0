<?php

namespace App\Services;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class LegacyQuotationDocumentExportService
{
    private const XLSX_MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private const PDF_MIME = 'application/pdf';

    public function export(array $query): JsonResponse|Response|StreamedResponse
    {
        $id = $query['id'] ?? null;
        $isPo = ($query['kind'] ?? null) === 'po';
        $format = $query['format'] ?? ($isPo ? 'pdf' : 'xlsx');
        if ($format === '') {
            $format = $isPo ? 'pdf' : 'xlsx';
        }
        if (! is_string($id) || $id === '') {
            return $this->error('Master BOQ downloads are disabled. Only saved quotations can be exported.', 403);
        }
        if ($isPo && $format !== 'pdf') {
            return $this->error('Use POs → Download PDF to download this PO.', 400);
        }
        if (! in_array($format, ['pdf', 'xlsx'], true)) {
            return $this->error('Unsupported export format', 400);
        }

        try {
            $document = $isPo ? $this->purchaseOrder($id) : $this->quotation($id);
            if (isset($document['response'])) {
                return $document['response'];
            }
            $document['isPo'] = $isPo;
            $document['logoPath'] = public_path('legacy-quotation/logo.jpg');
            $document['signaturePath'] = public_path('legacy-quotation/signature.png');
            $document['logo'] = $this->imageData($document['logoPath']);
            $document['signature'] = $this->imageData($document['signaturePath']);
            $document['photos'] = $this->photos($document['lines'], $document['columns']);

            return $format === 'pdf'
                ? $this->pdf($document, $isPo)
                : $this->xlsx($document, $isPo);
        } catch (LegacyQuotationDocumentException $exception) {
            return $this->error($exception->getMessage(), $exception->status, $exception->details);
        }
    }

    private function quotation(string $id): array
    {
        $legacy = DB::connection('legacy');
        $quote = $legacy->table('quotations as q')
            ->leftJoin('record_numbers as n', static function ($join): void {
                $join->on('n.entity_id', '=', 'q.id')->where('n.kind', '=', 'quote');
            })->where('q.id', $id)
            ->select('q.*')->selectRaw('COALESCE(n.label, q.id) AS number')->first();
        if (! $quote) {
            throw new LegacyQuotationDocumentException('Quotation not found. Open Saved quotations → Refresh, then open the quotation again.', 404);
        }
        if ($quote->amendment_po_id) {
            $quote->amendment_po_number = $legacy->table('purchase_orders')->where('id', $quote->amendment_po_id)->value('po_number');
        }
        $draft = $legacy->table('quotation_drafts')->where('quote_id', $id)->where('deleted', 0)
            ->orderByDesc('updated')->first(['id', 'data']);
        if ($draft && $quote->status === 'Draft') {
            throw new LegacyQuotationDocumentException('This quotation has unfinished changes.', 409, [
                'recovery' => ['guidance' => 'Open the quotation → Resume unfinished changes → correct the highlighted fields → wait for Saved automatically → retry the download.'],
            ]);
        }

        $lines = $legacy->table('quotation_lines as l')
            ->leftJoin('quotation_line_approvals as a', 'a.line_id', '=', 'l.id')
            ->where('l.quote_id', $id)->orderBy('l.ordinal')
            ->select('l.*')->selectRaw("COALESCE(a.status, 'Not recorded') AS approval_status")
            ->get()->map(static fn (object $line): array => (array) $line)->all();
        $customData = $this->jsonObject($quote->custom_data ?? '{}');
        foreach ($lines as $index => &$line) {
            $line['extra'] = $customData['rows'][$index] ?? [];
        }
        unset($line);

        return [
            'quote' => (array) $quote,
            'lines' => $lines,
            'columns' => is_array($customData['columns'] ?? null) ? $customData['columns'] : [],
        ];
    }

    private function purchaseOrder(string $id): array
    {
        $legacy = DB::connection('legacy');
        $order = $legacy->table('purchase_orders')->where('id', $id)->first();
        if (! $order) {
            throw new LegacyQuotationDocumentException('This PO could not be found. Open POs → Refresh, then select the PO and download again.', 404);
        }
        $snapshot = $this->jsonObject($order->snapshot ?? '{}');
        $quote = is_array($snapshot['quote'] ?? null) ? $snapshot['quote'] : [];
        if ($quote === []) {
            throw new LegacyQuotationDocumentException('The saved PO snapshot is incomplete.', 400);
        }
        $quote['number'] = strtoupper((string) $order->po_number);
        $quote['quote_number'] = (string) $order->quote_number;
        $quote['created'] = (string) $order->created;
        $lines = is_array($snapshot['lines'] ?? null) ? $snapshot['lines'] : [];
        $columns = is_array($snapshot['customColumns'] ?? null) ? $snapshot['customColumns'] : [];
        foreach ($lines as &$line) {
            if (is_array($line)) {
                $line['extra'] = $line['extra'] ?? [];
            }
        }
        unset($line);

        return ['quote' => $quote, 'lines' => $lines, 'columns' => $columns];
    }

    private function photos(array $lines, array $columns): array
    {
        $ids = [];
        foreach ($lines as $line) {
            foreach ($columns as $column) {
                $columnId = (string) ($column['id'] ?? '');
                $imageId = $line['extra'][$columnId]['imageId'] ?? null;
                if (is_string($imageId) && $imageId !== '') {
                    $ids[$imageId] = true;
                }
            }
        }
        if ($ids === []) {
            return [];
        }

        $photos = [];
        foreach (DB::connection('legacy')->table('quotation_images')->whereIn('id', array_keys($ids))->get(['id', 'data']) as $record) {
            $encoded = (string) $record->data;
            if (str_starts_with($encoded, 'data:')) {
                $encoded = (string) substr($encoded, strpos($encoded, ',') + 1);
            }
            $bytes = base64_decode($encoded, true);
            $image = $bytes === false ? false : @getimagesizefromstring($bytes);
            if ($bytes === false || ! is_array($image) || ! in_array($image['mime'] ?? null, ['image/jpeg', 'image/png'], true)) {
                throw new LegacyQuotationDocumentException('A quotation image could not be decoded. Refresh the quotation and retry.', 400);
            }
            $photos[(string) $record->id] = [
                'bytes' => $bytes,
                'dataUri' => 'data:'.$image['mime'].';base64,'.base64_encode($bytes),
                'mime' => $image['mime'], 'extension' => $image['mime'] === 'image/png' ? 'png' : 'jpg',
                'width' => (int) $image[0], 'height' => (int) $image[1],
            ];
        }

        return $photos;
    }

    private function pdf(array $document, bool $isPo): Response
    {
        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('exports.legacy-quotation', $document)->render(), 'UTF-8');
        $pdf->setPaper('A4', 'portrait');
        $pdf->render();
        $canvas = $pdf->getCanvas();
        $font = $pdf->getFontMetrics()->getFont('DejaVu Sans', 'normal');
        $canvas->page_text(493, 819, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 8, [0.4, 0.4, 0.4]);
        $number = (string) ($document['quote']['number'] ?? 'quotation');
        $filename = $isPo ? preg_replace('/[^A-Za-z0-9._-]/', '_', $number).'.pdf' : $number.'.pdf';

        return response($pdf->output(), 200, $this->downloadHeaders(self::PDF_MIME, $filename));
    }

    private function xlsx(array $document, bool $isPo): StreamedResponse
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle($isPo ? 'Purchase Order' : 'Quotation');
        $quote = $document['quote'];
        $customColumns = $document['columns'];
        $lastColumnIndex = 7 + count($customColumns);
        $lastColumn = Coordinate::stringFromColumnIndex($lastColumnIndex);
        $sheet->mergeCells('A1:D3');
        $sheet->mergeCells('E1:'.$lastColumn.'1');
        $sheet->setCellValue('E1', $isPo ? 'PURCHASE ORDER' : (! empty($quote['amendment_po_id']) ? 'PO AMENDMENT QUOTATION' : 'QUOTATION'));
        $sheet->setCellValue('E2', 'To: '.(string) ($quote['client'] ?? ''));
        $sheet->setCellValue('E3', ($isPo ? 'PO No.: ' : 'Quotation No.: ').(string) ($quote['number'] ?? ''));
        $sheet->setCellValue('A4', 'Location: '.((string) ($quote['location'] ?? '') ?: '—'));
        $sheet->setCellValue($lastColumn.'4', 'Date: '.$this->displayDate((string) ($quote['created'] ?? '')));
        $sheet->mergeCells('A5:'.$lastColumn.'5');
        $sheet->setCellValue('A5', 'Subject: '.(string) ($quote['project'] ?? ''));
        $sheet->mergeCells('A6:'.$lastColumn.'6');
        $sheet->setCellValue('A6', 'Reference: '.((string) ($quote['reference'] ?? '') ?: '—'));
        $sheet->mergeCells('A7:'.$lastColumn.'7');
        $sheet->setCellValue('A7', 'Dear Sir / Madam,  Greetings from Elite Space Interiors.');
        $sheet->mergeCells('A8:'.$lastColumn.'8');
        $sheet->setCellValue('A8', 'As discussed, please find our commercial offer below. We look forward to your valued order.');
        if (isset($document['logoPath'])) {
            $this->drawing($sheet, $document['logoPath'], 'A1', 190);
        }
        $sheet->getRowDimension(1)->setRowHeight(26);
        foreach ([2 => 24, 3 => 24, 4 => 24, 5 => 30, 6 => 24, 7 => 24, 8 => 34] as $row => $height) {
            $sheet->getRowDimension($row)->setRowHeight($height);
        }

        $headers = ['No.', 'Work item', 'Description / specification', 'Unit', 'Quantity', 'Rate (INR)', 'Amount (INR)'];
        foreach ($customColumns as $column) {
            $headers[] = (string) ($column['title'] ?? 'Extra');
        }
        $headerRow = 10;
        foreach ($headers as $columnIndex => $header) {
            $sheet->setCellValue(Coordinate::stringFromColumnIndex($columnIndex + 1).$headerRow, $header);
        }
        $sheet->getStyle('A'.$headerRow.':'.$lastColumn.$headerRow)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '8F3037']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $sheet->getRowDimension($headerRow)->setRowHeight(34);
        $rowIndex = $headerRow + 1;
        $imageLocations = [];
        foreach ($document['lines'] as $lineIndex => $line) {
            $line = (array) $line;
            $description = trim((string) ($line['description'] ?? ''));
            $specification = trim((string) ($line['specification'] ?? ''));
            $sheet->setCellValue('A'.$rowIndex, $lineIndex + 1);
            $sheet->setCellValue('B'.$rowIndex, $description);
            $sheet->setCellValue('C'.$rowIndex, $specification);
            $sheet->setCellValue('D'.$rowIndex, (string) ($line['unit'] ?? ''));
            $sheet->setCellValue('E'.$rowIndex, (float) ($line['quantity'] ?? 0));
            $sheet->setCellValue('F'.$rowIndex, (float) ($line['rate'] ?? 0));
            $sheet->setCellValue('G'.$rowIndex, '=E'.$rowIndex.'*F'.$rowIndex);
            foreach ($customColumns as $offset => $column) {
                $columnId = (string) ($column['id'] ?? '');
                $extra = (array) ($line['extra'][$columnId] ?? []);
                $text = (string) ($extra['text'] ?? '');
                $photoId = (string) ($extra['imageId'] ?? '');
                if ($photoId !== '' && isset($document['photos'][$photoId])) {
                    $imageLocations[] = ['id' => $photoId, 'cell' => Coordinate::stringFromColumnIndex(8 + $offset).$rowIndex];
                }
                $sheet->setCellValue(Coordinate::stringFromColumnIndex(8 + $offset).$rowIndex, $text);
            }
            $sheet->getStyle('A'.$rowIndex.':'.$lastColumn.$rowIndex)->applyFromArray([
                'alignment' => ['vertical' => Alignment::VERTICAL_TOP, 'wrapText' => true],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'D0D0D0']]],
            ]);
            $hasImage = false;
            foreach ($customColumns as $column) {
                $extra = (array) ($line['extra'][(string) ($column['id'] ?? '')] ?? []);
                $hasImage = $hasImage || (! empty($extra['imageId']) && isset($document['photos'][(string) $extra['imageId']]));
            }
            $sheet->getRowDimension($rowIndex)->setRowHeight(max($hasImage ? 78 : 38, min(180, 24 + 14 * max(substr_count($description, "\n") + 1, substr_count($specification, "\n") + 1))));
            $rowIndex++;
        }
        $lastItemRow = max($headerRow, $rowIndex - 1);
        $subtotalRow = $rowIndex + 1;
        $taxRow = $subtotalRow + 1;
        $totalRow = $taxRow + 1;
        $sheet->mergeCells('A'.$subtotalRow.':F'.$subtotalRow);
        $sheet->setCellValue('A'.$subtotalRow, 'Subtotal');
        $sheet->setCellValue('G'.$subtotalRow, $lastItemRow === $headerRow ? '=0' : '=SUM(G'.($headerRow + 1).':G'.$lastItemRow.')');
        $sheet->mergeCells('A'.$taxRow.':F'.$taxRow);
        $sheet->setCellValue('A'.$taxRow, 'Tax ('.(float) ($quote['tax'] ?? 0).'%)');
        $sheet->setCellValue('G'.$taxRow, '=G'.$subtotalRow.'*'.((float) ($quote['tax'] ?? 0)).'/100');
        $sheet->mergeCells('A'.$totalRow.':F'.$totalRow);
        $sheet->setCellValue('A'.$totalRow, 'Grand total (INR)');
        $sheet->setCellValue('G'.$totalRow, '=G'.$subtotalRow.'+G'.$taxRow);
        $sheet->getStyle('A'.$subtotalRow.':G'.$totalRow)->applyFromArray(['font' => ['bold' => true], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8F0F1']]]);
        $termsRow = $totalRow + 2;
        $sheet->mergeCells('A'.$termsRow.':'.$lastColumn.$termsRow);
        $sheet->setCellValue('A'.$termsRow, 'Terms and conditions');
        $sheet->getStyle('A'.$termsRow)->getFont()->setBold(true);
        $termsRow++;
        foreach (explode("\n", (string) ($quote['terms'] ?? '—')) as $term) {
            $sheet->mergeCells('A'.$termsRow.':'.$lastColumn.$termsRow);
            $sheet->setCellValue('A'.$termsRow, $term);
            $sheet->getStyle('A'.$termsRow)->getAlignment()->setWrapText(true);
            $sheet->getRowDimension($termsRow)->setRowHeight(max(22, min(96, 18 + 14 * (int) ceil(mb_strlen($term, 'UTF-8') / 110))));
            $termsRow++;
        }
        $signatureRow = $termsRow + 1;
        $sheet->mergeCells('E'.$signatureRow.':'.$lastColumn.$signatureRow);
        $sheet->setCellValue('E'.$signatureRow, 'For Elite Space Interiors');
        $sheet->getStyle('E'.$signatureRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $signatureRow++;
        if (isset($document['signaturePath']) && ! $isPo) {
            $this->drawing($sheet, $document['signaturePath'], 'F'.$signatureRow, 92);
        }
        $signatureRow += 6;
        $sheet->mergeCells('E'.$signatureRow.':'.$lastColumn.$signatureRow);
        $sheet->setCellValue('E'.$signatureRow, 'Authorized Signatory');
        $sheet->getStyle('E'.$signatureRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        foreach (['A' => 6, 'B' => 30, 'C' => 60, 'D' => 12, 'E' => 15, 'F' => 17, 'G' => 18] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        for ($index = 8; $index <= $lastColumnIndex; $index++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($index))->setWidth(26);
        }
        $sheet->getStyle('E'.($headerRow + 1).':G'.$totalRow)->getNumberFormat()->setFormatCode('#,##,##0.00');
        $sheet->freezePane('A11');
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(1, $headerRow);
        $sheet->getPageMargins()->setTop(0.35)->setBottom(0.35)->setLeft(0.3)->setRight(0.3);

        $temporaryFiles = [];
        foreach ($imageLocations as $image) {
            $photo = $document['photos'][$image['id']];
            $path = $this->temporaryImage($photo, $temporaryFiles);
            $drawing = new Drawing;
            $drawing->setPath($path)->setCoordinates($image['cell'])->setHeight(92)->setWorksheet($sheet);
        }
        $filename = (string) ($quote['number'] ?? 'quotation').'.xlsx';
        if ($isPo) {
            $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($quote['number'] ?? 'purchase-order')).'.xlsx';
        }
        $headers = $this->downloadHeaders(self::XLSX_MIME, $filename);

        return new StreamedResponse(static function () use ($spreadsheet, $temporaryFiles): void {
            try {
                (new Xlsx($spreadsheet))->save('php://output');
            } finally {
                $spreadsheet->disconnectWorksheets();
                foreach ($temporaryFiles as $path) {
                    if (is_file($path)) {
                        @unlink($path);
                    }
                }
            }
        }, 200, $headers);
    }

    private function drawing($sheet, string $path, string $cell, int $height): void
    {
        $drawing = new Drawing;
        $drawing->setPath($path);
        $drawing->setCoordinates($cell);
        $drawing->setHeight($height);
        $drawing->setWorksheet($sheet);
    }

    private function temporaryImage(array $photo, array &$files): string
    {
        $basePath = tempnam(sys_get_temp_dir(), 'esi-export-');
        if (! is_string($basePath)) {
            throw new \RuntimeException('Could not create an image temp file.');
        }
        @unlink($basePath);
        $path = $basePath.'.'.$photo['extension'];
        if (file_put_contents($path, $photo['bytes'], LOCK_EX) === false) {
            throw new \RuntimeException('Could not write an image temp file.');
        }
        $files[] = $path;

        return $path;
    }

    private function imageData(string $path): string
    {
        $bytes = file_get_contents($path);
        if (! is_string($bytes)) {
            throw new \RuntimeException('Quotation export branding assets are missing.');
        }
        $mime = str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg';

        return 'data:'.$mime.';base64,'.base64_encode($bytes);
    }

    private function downloadHeaders(string $mime, string $filename): array
    {
        $fallback = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?: 'quotation-export';

        return [
            'Content-Type' => $mime,
            'Content-Disposition' => (new ResponseHeaderBag)->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename, $fallback),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];
    }

    private function jsonObject(mixed $value): array
    {
        $decoded = json_decode((string) ($value ?: '{}'), true, flags: JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }

    private function displayDate(string $date): string
    {
        $parts = explode('-', substr($date, 0, 10));

        return count($parts) === 3 ? implode('-', array_reverse($parts)) : $date;
    }

    private function error(string $message, int $status, array $details = []): JsonResponse
    {
        return response()->json(['error' => $message, ...$details], $status)->header('Cache-Control', 'private, no-store');
    }
}

final class LegacyQuotationDocumentException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
