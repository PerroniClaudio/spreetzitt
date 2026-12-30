<?php

namespace App\Http\Controllers;

use App\Models\EmailDelivery;
use App\Models\EmailDeliveryAttempt;
use App\Models\UserImport;
use App\Services\Email\ReportEmail;
use App\Services\Email\TrackedEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class EmailDeliveryController extends Controller
{
    public function index(Request $request)
    {
        $query = $this->filtered($request);
        $counts = (clone $query)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $threshold = now()->subMinutes(5);
        $stalled = (clone $query)->ready()->where('available_at', '<', $threshold)->exists() &&
            ! EmailDeliveryAttempt::where('created_at', '>=', $threshold)->exists();

        $deliveries = $query->select([
            'id', 'kind', 'source_id', 'ticket_id', 'company_id', 'import_id', 'user_id',
            'recipient', 'status', 'available_at', 'created_at',
        ])
            ->latest('id')->paginate(30);

        return response()->json(['deliveries' => $deliveries, 'counts' => $counts, 'stalled' => $stalled]);
    }

    public function show(Request $request, int $delivery)
    {
        $delivery = $this->visible($request)->with(['attempts' => fn ($query) => $query->latest()->latest('id')])
            ->findOrFail($delivery);

        return response()->json(['delivery' => $this->present($delivery)]);
    }

    public function summaries(Request $request)
    {
        $filters = $request->validate([
            'kind' => 'required_without:ticket_id|string|max:48',
            'ticket_id' => 'required_without:kind|integer|min:1',
            'source_ids' => 'array|max:1000',
            'source_ids.*' => 'integer|min:1',
        ]);
        $query = $this->visible($request);
        if (isset($filters['ticket_id'])) {
            $query->where('ticket_id', $filters['ticket_id']);
        } else {
            $query->where('kind', $filters['kind'])->whereIn('source_id', $filters['source_ids'] ?? []);
        }

        $summaries = [];
        $batches = [];
        foreach ($query->select('kind', 'source_id', 'status', 'batch_key', 'id')->latest('id')->cursor() as $row) {
            $kind = $row->kind === 'ticket_closed' ? 'ticket_update' : $row->kind;
            $key = $kind.':'.$row->source_id;
            if ($row->batch_key) {
                $batches[$key] ??= $row->batch_key;
                if ($batches[$key] !== $row->batch_key) {
                    continue;
                }
            }

            $summaries[$key][$row->status] = ($summaries[$key][$row->status] ?? 0) + 1;
        }

        return response()->json(['summaries' => (object) $summaries]);
    }

    public function imports(Request $request)
    {
        $visible = $this->visible($request);
        $user = $request->user();
        $query = UserImport::query();
        if (! $user->is_admin) {
            // Batch totals may contain rows from other companies when a global admin imported the file.
            $query->where('company_id', $user->selectedCompany()?->id)
                ->whereNotNull('company_id');
        }

        $batches = $query->latest()->paginate(25);
        $counts = $visible->whereIn('import_id', $batches->pluck('id'))->selectRaw('import_id, status, count(*) as total')
            ->groupBy('import_id', 'status')->get()->groupBy('import_id');
        $batches->through(fn (UserImport $batch) => [
            'id' => $batch->id,
            'created_at' => $batch->created_at,
            'created_count' => $batch->created_count,
            'skipped_count' => $batch->skipped_count,
            'counts' => $counts->get($batch->id)?->pluck('total', 'status') ?? (object) [],
        ]);

        return response()->json(['imports' => $batches]);
    }

    public function retry(Request $request, TrackedEmail $mail)
    {
        $selection = $request->validate([
            'ids' => 'array|min:1|max:100',
            'ids.*' => 'integer|min:1',
        ]);
        $query = $this->filtered($request);
        abort_unless(! empty($selection['ids']) || $request->filled('import_id') ||
            ($request->filled('kind') && $request->filled('source_id')), 422, 'Seleziona un invio o un gruppo di invii.');
        if (! empty($selection['ids'])) {
            $query->whereIn('id', $selection['ids']);
        }

        $queued = 0;
        $query->whereIn('status', EmailDelivery::FAILED)->chunkById(100, function ($deliveries) use ($mail, $request, &$queued) {
            foreach ($deliveries as $delivery) {
                if ($mail->resend($delivery, $request->user(), wake: false)) {
                    $queued++;
                }
            }
        });

        if ($queued) {
            TrackedEmail::wake();
        }

        return response()->json(['queued' => $queued], 202);
    }

    public function resolve(Request $request, int $delivery)
    {
        abort_unless($request->user()->is_admin, 403);
        $data = $request->validate(['status' => ['required', Rule::in(['delivered', 'bounced'])]]);

        DB::transaction(function () use ($request, $delivery, $data) {
            $delivery = $this->visible($request)->lockForUpdate()->findOrFail($delivery);
            abort_unless(in_array($delivery->status, ['accepted', 'uncertain'], true), 409);
            $attempt = $delivery->attempts()->whereKey($delivery->current_attempt_id)->lockForUpdate()->firstOrFail();
            $attempt->update([
                'status' => $data['status'],
                'resolved_by' => $request->user()->id,
                'resolved_at' => now(),
                'error_code' => $data['status'] === 'bounced' ? 'manual_bounce' : null,
                'error' => null,
            ]);
            $delivery->update(['status' => $data['status']]);
            ReportEmail::updateLegacyStatus($delivery);
        });

        return response()->noContent();
    }

    private function present(EmailDelivery $delivery): EmailDelivery
    {
        $canResend = TrackedEmail::canResend($delivery);
        if ($canResend && isset(ReportEmail::MODELS[$delivery->kind])) {
            $canResend = ReportEmail::isCurrent($delivery);
        }

        if ($canResend && $delivery->kind !== 'welcome' && ! isset(ReportEmail::MODELS[$delivery->kind]) && $delivery->status === 'bounced') {
            $canResend = $delivery->attempts->firstWhere('id', $delivery->current_attempt_id)?->error_code !== 'hard_bounce';
        }

        $delivery->setAttribute('can_resend', $canResend);

        return $delivery->makeHidden(['company_visible', 'current_attempt_id', 'automatic_attempts', 'batch_key', 'priority']);
    }

    private function visible(Request $request): Builder
    {
        $user = $request->user();
        abort_unless($user->is_admin || $user->is_company_admin, 403);

        return EmailDelivery::visibleTo($user);
    }

    private function filtered(Request $request): Builder
    {
        // Accept scalar filters from existing deep links and arrays from the filter form.
        foreach (['kind', 'status'] as $name) {
            if ($request->has($name)) {
                $request->merge([$name => Arr::wrap($request->input($name))]);
            }
        }

        $filters = $request->validate([
            'kind' => 'array|min:1|max:25',
            'kind.*' => 'required|string|max:48',
            'source_id' => 'integer|min:1',
            'ticket_id' => 'integer|min:1',
            'company_id' => 'integer|min:1',
            'import_id' => 'uuid',
            'recipient' => 'string|max:254',
            'status' => 'array|min:1|max:25',
            'status.*' => ['required', Rule::in(EmailDelivery::STATUS)],
            'from' => 'date_format:Y-m-d',
            'until' => 'date_format:Y-m-d',
        ]);
        $query = $this->visible($request);

        foreach (array_intersect_key($filters, array_flip(['source_id', 'ticket_id', 'company_id', 'import_id'])) as $column => $value) {
            $query->where($column, $value);
        }

        if (isset($filters['kind'])) {
            $kinds = $filters['kind'];
            // A status update badge groups closure notices with the update that triggered them.
            if (isset($filters['source_id']) && in_array('ticket_update', $kinds, true)) {
                $kinds[] = 'ticket_closed';
            }

            $query->whereIn('kind', $kinds);
        }
        if (isset($filters['status'])) {
            $query->whereIn('status', $filters['status']);
        }

        if (isset($filters['recipient'])) {
            $query->where('recipient', 'like', '%'.addcslashes($filters['recipient'], '%_\\').'%');
        }
        if (isset($filters['from'])) {
            $query->whereDate('created_at', '>=', $filters['from']);
        }
        if (isset($filters['until'])) {
            $query->whereDate('created_at', '<=', $filters['until']);
        }

        return $query;
    }
}
