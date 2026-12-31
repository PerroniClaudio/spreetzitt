<?php

namespace App\Support;

use App\Jobs\GeneratePdfProjectReport;
use App\Jobs\GeneratePdfReport;
use App\Models\ProjectReportPdfExport;
use App\Models\TicketReportPdfExport;
use Illuminate\Support\Facades\Bus;

class PdfReportGeneration
{
    public static function dispatch(TicketReportPdfExport|ProjectReportPdfExport $report, bool $isRegeneration = false): void
    {
        try {
            Bus::dispatch($report instanceof ProjectReportPdfExport
                ? new GeneratePdfProjectReport($report, $isRegeneration)
                : new GeneratePdfReport($report, $isRegeneration));
        } catch (\Throwable $exception) {
            $report->newQuery()->whereKey($report->id)->where('is_generated', false)->where('is_failed', false)->update([
                'is_failed' => true,
                'error_message' => 'Errore durante l’avvio della generazione del report.',
            ]);

            throw $exception;
        }
    }
}
