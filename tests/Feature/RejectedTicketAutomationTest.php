<?php

use App\Models\Company;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\TicketTypeCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    config(['scout.driver' => 'null']);
});

function rejectedAutomationTicket(array $typeAttributes = [], array $ticketAttributes = []): Ticket
{
    $company = Company::factory()->create();
    $user = User::factory()->create(['password' => \Illuminate\Support\Facades\Hash::make('password')]);
    $type = TicketType::factory()->create(array_merge([
        'company_id' => $company->id,
        'ticket_type_category_id' => TicketTypeCategory::factory()->create()->id,
        'expected_processing_time' => 20,
        'is_scheduling' => true,
        'is_master' => false,
        'is_project' => false,
    ], $typeAttributes));

    return Ticket::withoutSyncingToSearch(fn () => Ticket::create(array_merge([
        'user_id' => $user->id,
        'company_id' => $company->id,
        'type_id' => $type->id,
        'status' => 0,
        'description' => 'Ticket di test',
        'duration' => 0,
        'sla_take' => 60,
        'sla_solve' => 120,
        'priority' => 'low',
    ], $ticketAttributes)));
}

it('sets the minimum time and approves scheduling when a ticket is rejected', function () {
    $ticket = rejectedAutomationTicket();
    Ticket::withoutSyncingToSearch(fn () => $ticket->update(['is_rejected' => true]));
    $ticket->refresh();

    expect($ticket->actual_processing_time)->toBe(20)
        ->and((bool) $ticket->is_scheduling_time_approved)->toBeTrue()
        ->and((bool) $ticket->is_billing_validated)->toBeTrue();
});

it('preserves an existing time and leaves ordinary tickets without scheduling approval', function () {
    $ticket = rejectedAutomationTicket(['is_scheduling' => false], ['actual_processing_time' => 40]);
    Ticket::withoutSyncingToSearch(fn () => $ticket->update(['is_rejected' => true]));
    $ticket->refresh();

    expect($ticket->actual_processing_time)->toBe(40)
        ->and((bool) $ticket->is_scheduling_time_approved)->toBeFalse();
});

it('rounds rejected ticket processing time up to five minutes', function () {
    $ticket = rejectedAutomationTicket(['expected_processing_time' => 11]);
    Ticket::withoutSyncingToSearch(fn () => $ticket->update(['is_rejected' => true]));

    expect($ticket->refresh()->actual_processing_time)->toBe(15);
});
