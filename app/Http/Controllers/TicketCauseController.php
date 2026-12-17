<?php

namespace App\Http\Controllers;

use App\Models\TicketCause;
use App\Support\RejectedCause;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TicketCauseController extends Controller
{
    public function index(Request $request)
    {
        $query = TicketCause::query()->orderBy('name');

        return response()->json(['causes' => $query->get()]);
    }

    public function all(Request $request)
    {
        $query = TicketCause::withTrashed()->orderBy('name');

        return response()->json(['causes' => $query->get()]);
    }

    public function store(Request $request)
    {
        $authUser = $request->user();
        if(!$authUser->is_superadmin) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('ticket_causes', 'name')],
        ]);

        if (RejectedCause::matches($validated['name']) && RejectedCause::query(TicketCause::class)->exists()) {
            return response()->json(['message' => 'La causa Rifiutato esiste già.'], 422);
        }

        $ticketCause = TicketCause::create($validated);

        return response()->json($ticketCause, 201);
    }

    public function show(TicketCause $ticketCause)
    {
        return response()->json($ticketCause);
    }

    public function update(Request $request, TicketCause $ticketCause)
    {
        $authUser = $request->user();
        if(!$authUser->is_superadmin) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('ticket_causes', 'name')->ignore($ticketCause->id)],
        ]);

        if (RejectedCause::matches($ticketCause->name)) {
            return response()->json(['message' => 'La causa Rifiutato è riservata e non può essere modificata.'], 422);
        }
        if (RejectedCause::matches($validated['name']) && RejectedCause::query(TicketCause::class)->exists()) {
            return response()->json(['message' => 'La causa Rifiutato esiste già.'], 422);
        }

        $ticketCause->update($validated);

        return response()->json($ticketCause);
    }

    public function destroy(Request $request, TicketCause $ticketCause)
    {
        $authUser = $request->user();
        if(!$authUser->is_superadmin) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if (RejectedCause::matches($ticketCause->name)) {
            return response()->json(['message' => 'La causa Rifiutato è riservata e non può essere eliminata.'], 422);
        }

        $ticketCause->delete();

        return response()->json(['message' => 'Ticket cause soft deleted'], 200);
    }

    public function forceDestroy(Request $request, $id)
    {
        $authUser = $request->user();
        if(!$authUser->is_superadmin) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $ticketCause = TicketCause::withTrashed()->findOrFail($id);
        if (RejectedCause::matches($ticketCause->name)) {
            return response()->json(['message' => 'La causa Rifiutato è riservata e non può essere eliminata.'], 422);
        }

        $ticketCause->forceDelete();

        return response()->json(null, 204);
    }

    public function restore(Request $request, $id)
    {
        $authUser = $request->user();
        if(!$authUser->is_superadmin) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $ticketCause = TicketCause::withTrashed()->findOrFail($id);
        $ticketCause->restore();

        return response()->json($ticketCause, 200);
    }
}
