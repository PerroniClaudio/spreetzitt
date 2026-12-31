<?php

namespace App\Http\Controllers;

use App\Models\ProjectReportPdfExport;
use App\Models\TicketReportPdfExport;
use App\Support\PdfReportGeneration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FinalizePdfReportController extends Controller
{
    public function ticket(Request $request, TicketReportPdfExport $ticketReportPdfExport): JsonResponse
    {
        return $this->finalize($request, $ticketReportPdfExport);
    }

    public function project(Request $request, ProjectReportPdfExport $projectReportPdfExport): JsonResponse
    {
        return $this->finalize($request, $projectReportPdfExport);
    }

    private function finalize(Request $request, TicketReportPdfExport|ProjectReportPdfExport $preview): JsonResponse
    {
        abort_unless($request->user()->is_admin, 403);

        [$report, $created] = DB::transaction(function () use ($request, $preview) {
            $preview = $preview->newQuery()->lockForUpdate()->findOrFail($preview->id);
            abort_unless($preview->is_preview && $preview->is_generated, 422, 'Serve un’anteprima già generata.');

            $final = $preview->finalReport()->first();
            if ($final) {
                return [$final, false];
            }

            $name = Str::after($preview->file_name, 'anteprima_');
            $parameters = $preview->only(['company_id', 'start_date', 'end_date', 'optional_parameters']);
            if ($preview instanceof ProjectReportPdfExport) {
                $parameters['project_id'] = $preview->project_id;
            }

            $final = $preview->finalReport()->create($parameters + [
                'file_name' => $name,
                'file_path' => dirname($preview->file_path).'/'.$name,
                'user_id' => $request->user()->id,
            ]);

            return [$final, true];
        });

        if ($created) {
            try {
                PdfReportGeneration::dispatch($report);
            } catch (\Throwable $exception) {
                report($exception);

                return response()->json(['message' => 'Errore durante l’avvio della generazione. Puoi riprovare dalla riga del definitivo.'], 500);
            }
        }

        return response()->json(['report' => $report], $created ? 202 : 200);
    }
}
