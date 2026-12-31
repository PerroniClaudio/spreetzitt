<?php

namespace App\Http\Controllers;

use App\Models\ProjectReportPdfExport;
use App\Models\TicketReportPdfExport;
use App\Support\PdfReportGeneration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PdfReportVersionController extends Controller
{
    public function finalizeTicket(Request $request, TicketReportPdfExport $ticketReportPdfExport): JsonResponse
    {
        return $this->finalize($request, $ticketReportPdfExport);
    }

    public function finalizeProject(Request $request, ProjectReportPdfExport $projectReportPdfExport): JsonResponse
    {
        return $this->finalize($request, $projectReportPdfExport);
    }

    public function previewTicket(Request $request, TicketReportPdfExport $ticketReportPdfExport): JsonResponse
    {
        return $this->createPreview($request, $ticketReportPdfExport);
    }

    public function previewProject(Request $request, ProjectReportPdfExport $projectReportPdfExport): JsonResponse
    {
        return $this->createPreview($request, $projectReportPdfExport);
    }

    private function createPreview(Request $request, TicketReportPdfExport|ProjectReportPdfExport $final): JsonResponse
    {
        abort_unless($request->user()->is_admin, 403);

        [$preview, $created] = DB::transaction(function () use ($request, $final) {
            $final = $final->newQuery()->lockForUpdate()->findOrFail($final->id);
            abort_if($final->is_preview, 422, 'Seleziona un report definitivo.');

            if ($final->preview_id) {
                return [$final->newQuery()->findOrFail($final->preview_id), false];
            }

            abort_unless($final->is_failed && ! $final->is_generated, 422, 'Serve un definitivo con un errore di generazione.');

            $name = 'anteprima_'.Str::uuid().'_'.$final->id.'.pdf';
            $preview = $final->newQuery()->create($this->parameters($final) + [
                'is_preview' => true,
                'file_name' => $name,
                'file_path' => dirname($final->file_path).'/'.$name,
                'user_id' => $request->user()->id,
            ]);
            $final->forceFill(['preview_id' => $preview->id])->save();

            return [$preview, true];
        });

        return $this->dispatchVersion($preview, $created);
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
            $final = $preview->finalReport()->create($this->parameters($preview) + [
                'file_name' => $name,
                'file_path' => dirname($preview->file_path).'/'.$name,
                'user_id' => $request->user()->id,
            ]);

            return [$final, true];
        });

        return $this->dispatchVersion($report, $created);
    }

    private function parameters(TicketReportPdfExport|ProjectReportPdfExport $report): array
    {
        $parameters = $report->only(['company_id', 'start_date', 'end_date', 'optional_parameters']);
        if ($report instanceof ProjectReportPdfExport) {
            $parameters['project_id'] = $report->project_id;
        }

        if ($report->is_ai_generated) {
            $parameters += $report->only(['is_ai_generated', 'ai_query', 'ai_prompt']);
        }

        return $parameters;
    }

    private function dispatchVersion(TicketReportPdfExport|ProjectReportPdfExport $report, bool $created): JsonResponse
    {
        if ($created) {
            try {
                PdfReportGeneration::dispatch($report);
            } catch (\Throwable $exception) {
                report($exception);

                return response()->json(['message' => 'Errore durante l’avvio della generazione. Riprova con Rigenera.'], 500);
            }
        }

        return response()->json(['report' => $report], $created ? 202 : 200);
    }
}
