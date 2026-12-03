<?php

namespace App\Http\Controllers;

use App\Services\LegacyQuotationDocumentExportService;
use Illuminate\Http\Request;
use Throwable;

final class LegacyDocumentExportController
{
    public function __invoke(Request $request, LegacyQuotationDocumentExportService $exports): mixed
    {
        try {
            return $exports->export($request->query());
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['error' => 'Quotation document could not be generated.'], 500)
                ->header('Cache-Control', 'private, no-store');
        }
    }
}
