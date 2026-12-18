<?php

use App\Jobs\SendCloseTicketEmail;
use App\Jobs\SendOpenTicketEmail;
use App\Models\Company;
use App\Models\Ticket;
use App\Models\TicketCause;
use App\Models\TicketMessage;
use App\Models\TicketStage;
use App\Models\TicketType;
use App\Models\TicketTypeCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    config(['app.linked_ticket_actions' => true, 'scout.driver' => 'null']);
    Queue::fake();
    $this->admin = User::factory()->create(['is_admin' => true, 'is_superadmin' => true, 'password' => Hash::make('password')]);
    $this->company = Company::factory()->create();
    $this->type = TicketType::factory()->create([
        'company_id' => $this->company->id,
        'ticket_type_category_id' => TicketTypeCategory::factory()->create()->id,
        'expected_processing_time' => 20,
        'is_master' => false,
        'is_project' => false,
        'is_scheduling' => false,
    ]);
    $this->newStage = TicketStage::where('system_key', 'new')->sole();
    $this->closedStage = TicketStage::where('system_key', 'closed')->sole();
    $this->ticketData = [
        'user_id' => $this->admin->id,
        'company_id' => $this->company->id,
        'type_id' => $this->type->id,
        'stage_id' => $this->newStage->id,
        'status' => 0,
        'description' => 'Ticket per il test dei collegamenti',
        'duration' => 0,
        'priority' => 'low',
        'sla_take' => 60,
        'sla_solve' => 120,
        'is_form_correct' => true,
        'is_rejected' => false,
    ];
    $this->parent = Ticket::create($this->ticketData);
    $this->opening = [
        'company' => $this->company->id,
        'type_id' => $this->type->id,
        'referer_it' => $this->admin->id,
        'description' => 'Nuovo ticket collegato',
        'parent_ticket_id' => $this->parent->id,
    ];
    $this->closure = [
        'message' => 'Intervento concluso',
        'workMode' => 'remote',
        'actualProcessingTime' => 20,
        'isRejected' => false,
        'sendMail' => true,
        'ticket_cause_id' => TicketCause::create(['name' => fake()->unique()->sentence()])->id,
    ];
    Sanctum::actingAs($this->admin);
    Queue::fake();
});

it('creates multiple related tickets without updating the origin', function () {
    $original = $this->parent->fresh()->getAttributes();
    for ($index = 0; $index < 2; $index++) {
        $this->postJson('/api/ticket', $this->opening + ['linked_ticket_action' => 'leave_open'])
            ->assertCreated()->assertJsonPath('ticket.parent_link_type', Ticket::PARENT_RELATED);
    }

    expect($this->parent->fresh()->getAttributes())->toEqual($original);
    expect($this->parent->statusUpdates()->count())->toBe(0);
    $this->getJson("/api/ticket/{$this->parent->id}")->assertOk()
        ->assertJsonCount(2, 'ticket.linked_children')
        ->assertJsonPath('ticket.child_ticket_id', null);
    Queue::assertPushed(SendOpenTicketEmail::class, 2);
    Queue::assertNotPushed(SendCloseTicketEmail::class);
});

it('uses ordinary closure rules and keeps the closed origin eligible for reopening', function () {
    $response = $this->post('/api/ticket', $this->opening + [
        'linked_ticket_action' => 'close',
        'linked_ticket_closure' => json_encode(array_replace($this->closure, [
            'message' => 'Intervento concluso. È stato aperto il ticket {{nuovo_ticket}}.',
        ])),
    ], ['Accept' => 'application/json'])->assertCreated()
        ->assertJsonPath('ticket.parent_link_type', Ticket::PARENT_RELATED);

    $parent = $this->parent->fresh();
    expect($parent->stage_id)->toBe($this->closedStage->id)
        ->and((bool) $parent->is_rejected)->toBeFalse()
        ->and($parent->actual_processing_time)->toBe(20);
    expect($parent->statusUpdates()->where('type', 'closing')->sole()->content)
        ->toBe('Intervento concluso. È stato aperto il ticket #'.$response->json('ticket.id').'.');
    $this->getJson("/api/ticket/{$parent->id}")->assertOk()->assertJsonPath('ticket.can_reopen', true);
    Queue::assertPushed(SendCloseTicketEmail::class, 1);

    $opening = $this->opening;
    unset($opening['parent_ticket_id']);
    $this->postJson('/api/ticket', $opening + ['reopen_parent_ticket_id' => $parent->id])
        ->assertCreated()->assertJsonPath('ticket.reopen_parent_id', $parent->id);
});

it('supports replacement with an independent incorrect form flag', function (bool $markIncorrect) {
    $this->postJson('/api/ticket', $this->opening + ['linked_ticket_action' => 'leave_open'])->assertCreated();
    $response = $this->postJson('/api/ticket', $this->opening + [
        'linked_ticket_action' => 'close',
        'linked_ticket_closure' => array_replace($this->closure, [
            'isRejected' => true,
            'mark_form_incorrect' => $markIncorrect,
        ]),
    ])->assertCreated()->assertJsonPath('ticket.parent_link_type', Ticket::PARENT_REPLACEMENT);

    $parent = $this->parent->fresh();
    expect((bool) $parent->is_rejected)->toBeTrue()
        ->and((bool) $parent->is_form_correct)->toBe(! $markIncorrect)
        ->and($parent->replacementTickets()->count())->toBe(1);
    expect($parent->statusUpdates()->where('type', 'closing')->sole()->content)
        ->toBe($this->closure['message']."\n\nTicket collegato: #".$response->json('ticket.id'));
    $this->getJson("/api/ticket/{$parent->id}")->assertOk()
        ->assertJsonPath('ticket.can_reopen', false)
        ->assertJsonCount(2, 'ticket.linked_children');
    $this->postJson('/api/ticket', $this->opening)->assertConflict();
})->with([true, false]);

it('leaves the origin and child count intact when closure fails', function () {
    $this->postJson('/api/ticket', $this->opening + [
        'linked_ticket_action' => 'close',
        'linked_ticket_closure' => array_replace($this->closure, ['actualProcessingTime' => 5]),
    ])->assertBadRequest();

    expect($this->parent->fresh()->stage_id)->toBe($this->newStage->id)
        ->and($this->parent->children()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('rolls back closure and linking when creation fails after the parent was closed', function () {
    Event::listen('eloquent.creating: '.TicketMessage::class, function () {
        throw new RuntimeException('Errore di test durante il salvataggio del messaggio');
    });

    $this->postJson('/api/ticket', $this->opening + [
        'linked_ticket_action' => 'close',
        'linked_ticket_closure' => $this->closure,
    ])->assertServerError();

    expect($this->parent->fresh()->stage_id)->toBe($this->newStage->id)
        ->and($this->parent->children()->count())->toBe(0)
        ->and($this->parent->statusUpdates()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('preserves the legacy behavior during the rollout and blocks the new writes while disabled', function () {
    config(['app.linked_ticket_actions' => false]);
    $this->postJson('/api/ticket', $this->opening + ['linked_ticket_action' => 'leave_open'])->assertNotFound();
    $legacy = $this->postJson('/api/ticket', $this->opening)->assertCreated()->json('ticket');

    expect($legacy['parent_link_type'])->toBeNull()
        ->and($this->parent->fresh()->stage_id)->toBe($this->closedStage->id)
        ->and((bool) $this->parent->fresh()->is_form_correct)->toBeFalse();
    $this->getJson("/api/ticket/{$this->parent->id}")->assertOk()
        ->assertJsonPath('ticket.child_ticket_id', $legacy['id'])
        ->assertJsonPath('ticket.linked_children.0.type', Ticket::PARENT_REPLACEMENT)
        ->assertJsonPath('ticket.can_manage_linked_tickets', false);
});

it('links an existing ticket once, rejects cycles and keeps the child on parent deletion', function () {
    $child = Ticket::create($this->ticketData);
    $other = Ticket::create($this->ticketData);
    $external = Ticket::create(array_replace($this->ticketData, ['company_id' => Company::factory()->create()->id]));
    $this->postJson("/api/ticket/{$this->parent->id}/linked-children", ['child_id' => $external->id])->assertUnprocessable();
    $this->postJson("/api/ticket/{$this->parent->id}/linked-children", ['child_id' => $child->id])->assertNoContent();
    $this->postJson("/api/ticket/{$this->parent->id}/linked-children", ['child_id' => $child->id])->assertNoContent();
    $this->postJson("/api/ticket/{$other->id}/linked-children", ['child_id' => $child->id])->assertConflict();
    $this->postJson("/api/ticket/{$child->id}/linked-children", ['child_id' => $this->parent->id])->assertConflict();

    $this->parent->delete();
    expect($child->fresh()->parent_ticket_id)->toBeNull()
        ->and($child->fresh()->stage_id)->toBe($this->newStage->id);
});

it('previews the opening details without linking the ticket or marking it read', function () {
    $child = Ticket::create($this->ticketData + [
        'admin_user_id' => $this->admin->id,
        'unread_mess_for_adm' => 2,
    ]);
    $url = "/api/ticket/{$this->parent->id}/linked-children/{$child->id}/preview";

    $this->getJson($url)->assertOk()->assertExactJson(['ticket' => [
        'id' => $child->id,
        'category' => $this->type->category->name,
        'type' => $this->type->name,
        'description' => $child->description,
    ]]);

    expect($child->fresh()->parent_ticket_id)->toBeNull()
        ->and($child->fresh()->unread_mess_for_adm)->toBe(2);

    $this->postJson("/api/ticket/{$this->parent->id}/linked-children", ['child_id' => $child->id])->assertNoContent();
    $this->getJson($url)->assertConflict();
    $this->getJson("/api/ticket/{$child->id}/linked-children/{$this->parent->id}/preview")->assertConflict();

    $external = Ticket::create(array_replace($this->ticketData, ['company_id' => Company::factory()->create()->id]));
    $this->getJson("/api/ticket/{$this->parent->id}/linked-children/{$external->id}/preview")->assertUnprocessable();
});

it('removes just the ordinary link and allows the child to be linked again', function () {
    $attributes = $this->ticketData + [
        'parent_ticket_id' => $this->parent->id,
        'parent_link_type' => Ticket::PARENT_RELATED,
    ];
    $child = Ticket::create($attributes);
    $sibling = Ticket::create($attributes);

    $this->deleteJson("/api/ticket/{$this->parent->id}/linked-children/{$child->id}")->assertNoContent();

    expect($child->fresh()->parent_ticket_id)->toBeNull()
        ->and($child->fresh()->parent_link_type)->toBeNull()
        ->and($child->fresh()->stage_id)->toBe($this->newStage->id)
        ->and($this->parent->children()->pluck('id')->all())->toBe([$sibling->id])
        ->and($this->parent->statusUpdates()->count())->toBe(0);
    $this->postJson("/api/ticket/{$this->parent->id}/linked-children", ['child_id' => $child->id])->assertNoContent();
});

it('protects replacement links from removal, including legacy links', function (?string $type) {
    $child = Ticket::create($this->ticketData + [
        'parent_ticket_id' => $this->parent->id,
        'parent_link_type' => $type,
    ]);

    $this->deleteJson("/api/ticket/{$this->parent->id}/linked-children/{$child->id}")->assertConflict();
    $this->deleteJson("/api/ticket/{$child->id}/linked-children/{$this->parent->id}")->assertNotFound();

    expect($child->fresh()->parent_ticket_id)->toBe($this->parent->id)
        ->and($child->fresh()->parent_link_type)->toBe($type);
})->with([Ticket::PARENT_REPLACEMENT, null]);

it('requires support privileges and only returns visible linked tickets', function () {
    $owner = User::factory()->create(['is_admin' => false, 'is_superadmin' => false, 'password' => Hash::make('password')]);
    $owner->companies()->attach($this->company->id);
    $this->parent->update(['user_id' => $owner->id]);
    $child = Ticket::create($this->ticketData + ['parent_ticket_id' => $this->parent->id, 'parent_link_type' => Ticket::PARENT_RELATED]);

    Sanctum::actingAs($owner);
    $this->postJson('/api/ticket', $this->opening + ['linked_ticket_action' => 'leave_open'])->assertForbidden();
    $this->postJson("/api/ticket/{$this->parent->id}/linked-children", ['child_id' => $child->id])->assertForbidden();
    $this->getJson("/api/ticket/{$this->parent->id}/linked-children/{$child->id}/preview")->assertForbidden();
    $this->deleteJson("/api/ticket/{$this->parent->id}/linked-children/{$child->id}")->assertForbidden();
    $this->getJson("/api/ticket/{$this->parent->id}")->assertOk()->assertJsonCount(0, 'ticket.linked_children');
});
