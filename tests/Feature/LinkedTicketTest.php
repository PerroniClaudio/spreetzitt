<?php

use App\Jobs\SendCloseTicketEmail;
use App\Jobs\SendOpenTicketEmail;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Ticket;
use App\Models\TicketCause;
use App\Models\TicketMessage;
use App\Models\TicketStage;
use App\Models\TicketType;
use App\Models\TicketTypeCategory;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    config(['scout.driver' => 'null']);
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

it('preserves the legacy replacement request alongside the new actions', function () {
    $legacy = $this->postJson('/api/ticket', $this->opening)->assertCreated()->json('ticket');

    expect($legacy['parent_link_type'])->toBeNull()
        ->and($this->parent->fresh()->stage_id)->toBe($this->closedStage->id)
        ->and((bool) $this->parent->fresh()->is_form_correct)->toBeFalse();
    $this->getJson("/api/ticket/{$this->parent->id}")->assertOk()
        ->assertJsonPath('ticket.child_ticket_id', $legacy['id'])
        ->assertJsonPath('ticket.linked_children.0.type', Ticket::PARENT_REPLACEMENT)
        ->assertJsonPath('ticket.can_manage_linked_tickets', true);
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
    $this->getJson("/api/ticket/{$this->parent->id}")->assertOk()
        ->assertJsonCount(0, 'ticket.linked_children')
        ->assertJsonPath('ticket.can_manage_linked_tickets', false);
});

it('uses the same closing payload in single and batch reports and returns typed links to support', function () {
    TicketMessage::create([
        'ticket_id' => $this->parent->id,
        'user_id' => $this->admin->id,
        'message' => '{"description":"Apertura"}',
    ]);

    $childId = $this->postJson('/api/ticket', $this->opening + [
        'linked_ticket_action' => 'close',
        'linked_ticket_closure' => $this->closure,
    ])->assertCreated()->json('ticket.id');
    $message = $this->closure['message']."\n\nTicket collegato: #".$childId;
    $report = $this->getJson("/api/ticket/{$this->parent->id}/report")->assertOk()
        ->assertJsonPath('closing_messages', $message)
        ->assertJsonPath('closing_message.message', $message)
        ->assertJsonPath('ticket_links.children.0', ['id' => $childId, 'type' => Ticket::PARENT_RELATED]);

    $filters = http_build_query([
        'company_id' => $this->company->id,
        'from' => now()->subDay()->toDateString(),
        'to' => now()->toDateString(),
        'type_filter' => 'all',
    ]);
    $batch = $this->getJson("/api/ticket-report/batch?{$filters}")->assertOk();
    $parentRow = collect($batch->json('data'))->firstWhere('data.id', $this->parent->id);
    expect($parentRow['closing_message'])->toBe($report->json('closing_message'));
});

it('builds a batch PDF without a prior preview and preserves the ticket link and closing text', function () {
    $this->type->category->update(['is_problem' => true, 'is_request' => false]);
    Brand::findOrFail($this->type->brand_id)->update(['logo_url' => null]);
    TicketMessage::create([
        'ticket_id' => $this->parent->id,
        'user_id' => $this->admin->id,
        'message' => '{"description":"Apertura"}',
    ]);
    $childId = $this->postJson('/api/ticket', $this->opening + [
        'linked_ticket_action' => 'close',
        'linked_ticket_closure' => array_replace($this->closure, ['isRejected' => true]),
    ])->assertCreated()->json('ticket.id');

    Pdf::shouldReceive('setOptions')->once();
    Pdf::shouldReceive('loadView')->once()->withArgs(function (string $view, array $data) use ($childId) {
        $row = collect($data['tickets'])->firstWhere('id', $this->parent->id);

        parse_str(parse_url($data['ticketOutcomesChartUrl'], PHP_URL_QUERY), $params);
        $chart = json_decode($params['c'], true, flags: JSON_THROW_ON_ERROR);

        return $view === 'pdf.exportbatch'
            && $chart['type'] === 'horizontalBar'
            && $chart['data']['labels'] === ['Rifiutati', 'Sostituiti', 'Form non corretto']
            && array_column($chart['data']['datasets'], 'label') === ['Request', 'Incident']
            && array_column($chart['data']['datasets'], 'data') === [[0, 0, 0], [1, 1, 0]]
            && $chart['options']['scales']['xAxes'][0]['stacked'] === true
            && $chart['options']['scales']['yAxes'][0]['stacked'] === true
            && $data['closedCorrectlyOutsideChart'] === 0
            && str_contains($row['closing_message']['message'], '#'.$childId)
            && str_ends_with($row['ticket_frontend_url'], '/support/user/ticket/'.$this->parent->id);
    })->andReturnSelf();
    Pdf::shouldReceive('download')->once()->andReturn(response('PDF di test'));

    $this->get('/api/ticket-report/pdf/batch?'.http_build_query([
        'company_id' => $this->company->id,
        'from' => now()->subDay()->toDateString(),
        'to' => now()->toDateString(),
        'type_filter' => 'all',
    ]))->assertOk()->assertSee('PDF di test');
});

it('allows company admins to read their own reports and denies reports for other companies', function () {
    $companyAdmin = User::factory()->create([
        'is_admin' => false,
        'is_company_admin' => true,
        'password' => Hash::make('password'),
    ]);
    $companyAdmin->companies()->attach($this->company->id);
    $external = Ticket::create(array_replace($this->ticketData, ['company_id' => Company::factory()->create()->id]));
    Sanctum::actingAs($companyAdmin);

    $this->getJson("/api/ticket/{$this->parent->id}/report")->assertOk()->assertJsonPath('ticket_links', null);
    $this->getJson("/api/ticket/{$external->id}/report")->assertForbidden();
    Http::fake();
    $this->postJson('/api/vertex-ai/generate-report', ['prompt' => 'Riepilogo dei ticket'])->assertForbidden();
    Http::assertNothingSent();
    $this->getJson("/api/ticket-report/pdf/{$external->id}")->assertForbidden();
    $this->getJson('/api/ticket-report/batch?'.http_build_query([
        'company_id' => $external->company_id,
        'from' => now()->subDay()->toDateString(),
        'to' => now()->toDateString(),
        'type_filter' => 'all',
        'useCache' => 1,
    ]))->assertForbidden();
    $this->getJson('/api/ticket-report/pdf/batch?'.http_build_query([
        'company_id' => $external->company_id,
        'from' => now()->subDay()->toDateString(),
        'to' => now()->toDateString(),
        'type_filter' => 'all',
    ]))->assertForbidden();
});

it('records each ordinary link change once and shows the actions on both tickets in admin activity', function () {
    $child = Ticket::create($this->ticketData);
    $url = "/api/ticket/{$this->parent->id}/linked-children";

    $this->postJson($url, ['child_id' => $child->id])->assertNoContent();
    $this->postJson($url, ['child_id' => $child->id])->assertNoContent();
    $this->deleteJson("{$url}/{$child->id}")->assertNoContent();

    $logs = $this->parent->ticketLogs()->get()->keyBy('type');
    expect($logs)->toHaveCount(2);
    foreach ($logs as $log) {
        expect((bool) $log->show_to_user)->toBeFalse()
            ->and($log->tickets()->pluck('tickets.id')->all())->toEqualCanonicalizing([$this->parent->id, $child->id]);
    }

    $date = now()->toDateString();
    $activity = $this->getJson("/api/ticket-admin-activity?start_date={$date}&end_date={$date}")->assertOk();
    $rows = collect($activity->json('tickets.data'))->keyBy('id');
    foreach ([$this->parent->id, $child->id] as $id) {
        expect(array_column($rows[$id]['inclusion_reasons'], 'count', 'type'))->toBe([
            'parent_links_count' => 1,
            'parent_unlinks_count' => 1,
        ]);
    }
});

it('counts rejections, replacements and incorrect forms by Request and Incident in the same period', function () {
    $relatedParent = Ticket::create($this->ticketData);
    $closedOutside = Ticket::create($this->ticketData);
    $lateReplacementParent = Ticket::create($this->ticketData);
    $ordinaryRejected = Ticket::create($this->ticketData);
    $wrongFormOnly = Ticket::create($this->ticketData);
    foreach ([
        [$this->parent, null, '2026-03-10 12:00:00'],
        [$this->parent, Ticket::PARENT_REPLACEMENT, '2026-03-12 12:00:00'],
        [$relatedParent, Ticket::PARENT_RELATED, '2026-03-10 12:00:00'],
        [$closedOutside, Ticket::PARENT_REPLACEMENT, '2026-03-09 12:00:00'],
        [$lateReplacementParent, Ticket::PARENT_REPLACEMENT, '2026-04-15 12:00:00'],
    ] as [$parent, $kind, $createdAt]) {
        $child = Ticket::create($this->ticketData + [
            'parent_ticket_id' => $parent->id,
            'parent_link_type' => $kind,
        ]);
        $child->forceFill(['created_at' => $createdAt])->save();
    }

    $row = fn (Ticket $ticket, string $closedAt, bool $isRejected, bool $isIncident = false, ?bool $isFormCorrect = true) => [
        'data' => [
            'id' => $ticket->id,
            'is_rejected' => $isRejected,
            'is_form_correct' => $isFormCorrect,
            'ticketType' => ['category' => ['is_problem' => $isIncident]],
        ],
        'closing_message' => ['date' => $closedAt],
    ];

    expect(\App\Support\TicketReportOutcomes::forPeriod([
        $row($this->parent, '2026-03-10 12:00:00', true, true, false),
        $row($relatedParent, '2026-03-10 12:00:00', false),
        $row($closedOutside, '2026-02-28 23:59:59', true, false, false),
        $row($lateReplacementParent, '2026-03-31 23:59:59', true),
        $row($ordinaryRejected, '2026-03-31 12:00:00', true, false, null),
        $row($wrongFormOnly, '2026-03-31 12:00:00', false, false, false),
    ], '2026-03-01', '2026-03-31'))->toBe([
        'request' => ['rejected' => 2, 'replaced' => 0, 'incorrect_form' => 1],
        'incident' => ['rejected' => 1, 'replaced' => 1, 'incorrect_form' => 1],
        'closed_correctly' => 1,
    ]);
});
