<?php

namespace App\Http\Controllers;

use App\Models\BillableValueCause;
use App\Support\RejectedCause;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BillableValueCauseController extends Controller
{
    public function index(Request $request)
    {
        $query = BillableValueCause::query()->orderBy('name');

        return response()->json(['causes' => $query->get()]);
    }

    public function all(Request $request)
    {
        $query = BillableValueCause::withTrashed()->orderBy('name');

        return response()->json(['causes' => $query->get()]);
    }

    public function store(Request $request)
    {
        $authUser = $request->user();
        if (! $authUser->is_superadmin) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('billable_value_causes', 'name')],
        ]);

        if (RejectedCause::matches($validated['name']) && RejectedCause::query(BillableValueCause::class)->exists()) {
            return response()->json(['message' => 'La causa Rifiutato esiste già.'], 422);
        }

        $billableValueCause = BillableValueCause::create($validated);

        return response()->json($billableValueCause, 201);
    }

    public function show(BillableValueCause $billableValueCause)
    {
        return response()->json($billableValueCause);
    }

    public function update(Request $request, BillableValueCause $billableValueCause)
    {
        $authUser = $request->user();
        if (! $authUser->is_superadmin) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('billable_value_causes', 'name')->ignore($billableValueCause->id)],
        ]);

        if (RejectedCause::matches($billableValueCause->name)) {
            return response()->json(['message' => 'La causa Rifiutato è riservata e non può essere modificata.'], 422);
        }
        if (RejectedCause::matches($validated['name']) && RejectedCause::query(BillableValueCause::class)->exists()) {
            return response()->json(['message' => 'La causa Rifiutato esiste già.'], 422);
        }

        $billableValueCause->update($validated);

        return response()->json($billableValueCause);
    }

    public function destroy(Request $request, BillableValueCause $billableValueCause)
    {
        $authUser = $request->user();
        if (! $authUser->is_superadmin) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if (RejectedCause::matches($billableValueCause->name)) {
            return response()->json(['message' => 'La causa Rifiutato è riservata e non può essere eliminata.'], 422);
        }

        $billableValueCause->delete();

        return response()->json(['message' => 'Billable value cause soft deleted'], 200);
    }

    public function forceDestroy(Request $request, $id)
    {
        $authUser = $request->user();
        if (! $authUser->is_superadmin) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $billableValueCause = BillableValueCause::withTrashed()->findOrFail($id);
        if (RejectedCause::matches($billableValueCause->name)) {
            return response()->json(['message' => 'La causa Rifiutato è riservata e non può essere eliminata.'], 422);
        }

        $billableValueCause->forceDelete();

        return response()->json(null, 204);
    }

    public function restore(Request $request, $id)
    {
        $authUser = $request->user();
        if (! $authUser->is_superadmin) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $billableValueCause = BillableValueCause::withTrashed()->findOrFail($id);
        $billableValueCause->restore();

        return response()->json($billableValueCause, 200);
    }
}
