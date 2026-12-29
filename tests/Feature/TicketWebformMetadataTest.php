<?php

use App\Exports\TicketsExport;
use App\Exports\UserReportExport;
use App\Jobs\GeneratePdfReport;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Hardware;
use App\Models\HardwareType;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\TicketReportExport;
use App\Models\TicketReportPdfExport;
use App\Models\TicketStage;
use App\Models\TicketType;
use App\Models\TicketTypeCategory;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    config(['scout.driver' => 'null']);
    Queue::fake();

    $this->admin = User::factory()->create([
        'is_admin' => true,
        'is_superadmin' => true,
        'password' => Hash::make('password'),
    ]);
    Sanctum::actingAs($this->admin);

    $this->company = Company::factory()->create();
    $brand = Brand::first() ?? Brand::factory()->create();
    $this->type = TicketType::factory()->create([
        'company_id' => $this->company->id,
        'brand_id' => $brand->id,
        'ticket_type_category_id' => TicketTypeCategory::factory()->create()->id,
        'is_master' => false,
        'is_project' => false,
        'is_scheduling' => false,
    ]);
    $this->type->typeFormField()->create([
        'field_name' => 'computers',
        'field_type' => 'hardware',
        'field_label' => 'PC interessati',
        'required' => false,
        'hardware_limit' => 1,
        'hardware_accessory_include' => 'both',
    ]);
    $this->hardware = Hardware::create([
        'make' => 'Dell',
        'model' => 'Latitude',
        'serial_number' => fake()->uuid(),
        'support_label' => 'PC test',
        'status_at_purchase' => 'new',
        'status' => 'active',
        'company_id' => $this->company->id,
    ]);
    $this->answers = [
        'PC interessati' => [(string) $this->hardware->id],
        'Immobili' => [(string) $this->hardware->id],
    ];
    $this->opening = [
        'type_id' => $this->type->id,
        'company' => $this->company->id,
        'description' => 'Descrizione apertura',
        'referer_it' => $this->admin->id,
        'messageData' => $this->answers,
    ];
});

it('saves hardware metadata on the form message for ordinary and structured openings', function () {
    $ticketId = $this->postJson('/api/ticket', $this->opening)->assertCreated()->json('ticket.id');
    $ticket = Ticket::findOrFail($ticketId);
    [$formMessage, $description] = $ticket->messages()->orderBy('id')->get()->all();

    expect(json_decode($formMessage->message, true))->toBe($this->answers)
        ->and($formMessage->webform_metadata)->toBe(['hardware_fields' => ['PC interessati']])
        ->and($description->message)->toBe($this->opening['description'])
        ->and($description->webform_metadata)->toBeNull()
        ->and($ticket->hardware()->pluck('hardware.id')->all())->toBe([$this->hardware->id]);

    $masterType = $this->type->replicate();
    $masterType->is_master = true;
    $masterType->save();
    $masterType->slaveTypes()->attach($this->type->id, ['is_required' => true]);
    $masterId = $this->postJson('/api/ticket', array_replace($this->opening, [
        'type_id' => $masterType->id,
        'messageData' => [],
        'slaveTickets' => json_encode([$this->opening]),
    ]))->assertCreated()->json('ticket.id');

    $slave = Ticket::where('master_id', $masterId)->sole();
    expect($slave->messages()->orderBy('id')->firstOrFail()->webform_metadata)
        ->toBe(['hardware_fields' => ['PC interessati']])
        ->and(Ticket::findOrFail($masterId)->messages()->orderBy('id')->firstOrFail()->webform_metadata)
        ->toBeNull();
});

it('saves the selected hardware fields for a massive import', function (bool $mergeRows) {
    config(['app.object_storage_method' => 'default', 'filesystems.default' => 'local']);
    Storage::fake('local');

    $this->post('/api/ticketmassive', [
        'data' => json_encode($this->opening + ['merge_rows' => $mergeRows, 'set_stage' => false]),
        'file' => UploadedFile::fake()->createWithContent('import.csv', "Identificativo\nAUDIT-1\n"),
    ], ['Accept' => 'application/json'])->assertOk();

    $ticket = Ticket::where('type_id', $this->type->id)->sole();
    $formMessage = $ticket->messages()->orderBy('id')->firstOrFail();
    expect(json_decode($formMessage->message, true))->toBe($this->answers + ['Identificativo' => 'AUDIT-1'])
        ->and($formMessage->webform_metadata)->toBe(['hardware_fields' => ['PC interessati']]);
})->with([true, false]);

it('backfills recognizable hardware answers only on first messages and can be run again', function () {
    $newStage = TicketStage::where('system_key', 'new')->sole();
    $createTicketWithMessage = function (string $message, ?array $metadata = null) use ($newStage): TicketMessage {
        $ticket = Ticket::create([
            'description' => $this->opening['description'],
            'type_id' => $this->type->id,
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'stage_id' => $newStage->id,
            'status' => 0,
            'duration' => 0,
            'priority' => 'low',
            'sla_take' => 60,
            'sla_solve' => 120,
        ]);

        return $ticket->messages()->create([
            'user_id' => $this->admin->id,
            'message' => $message,
            'webform_metadata' => $metadata,
        ]);
    };

    $answers = json_encode($this->answers);
    $formMessage = $createTicketWithMessage($answers);
    $wrongShape = $createTicketWithMessage(json_encode(['PC interessati' => '123']));
    $ambiguous = $createTicketWithMessage(json_encode(['Campo eliminato' => [$this->hardware->id]]));
    $existingMetadata = $createTicketWithMessage($answers, ['software_fields' => ['Licenze']]);
    $reply = $wrongShape->ticket->messages()->create(['user_id' => $this->admin->id, 'message' => $answers]);

    $this->artisan('tickets:backfill-webform-hardware', ['--dry-run' => true, '--chunk' => 2])
        ->expectsOutputToContain('Simulazione')
        ->assertSuccessful();
    expect($formMessage->fresh()->webform_metadata)->toBeNull();

    $this->artisan('tickets:backfill-webform-hardware', ['--chunk' => 2])->assertSuccessful();
    expect($formMessage->fresh()->webform_metadata)->toBe(['hardware_fields' => ['PC interessati']])
        ->and($formMessage->fresh()->message)->toBe($answers)
        ->and($formMessage->fresh()->getRawOriginal('updated_at'))->toBe($formMessage->getRawOriginal('updated_at'))
        ->and($wrongShape->fresh()->webform_metadata)->toBeNull()
        ->and($ambiguous->fresh()->webform_metadata)->toBeNull()
        ->and($existingMetadata->fresh()->webform_metadata)->toBe(['software_fields' => ['Licenze']])
        ->and($reply->fresh()->webform_metadata)->toBeNull();

    $this->type->typeFormField()->delete();
    $this->artisan('tickets:backfill-webform-hardware', ['--chunk' => 2])->assertSuccessful();
    expect($formMessage->fresh()->webform_metadata)->toBe(['hardware_fields' => ['PC interessati']]);
});

it('uses the saved hardware labels in ticket messages, reports and exports after the form changes', function () {
    $answers = $this->answers + ['Altro campo' => 'Risposta originale'];
    $ticketId = $this->postJson('/api/ticket', array_replace($this->opening, ['messageData' => $answers]))
        ->assertCreated()->json('ticket.id');
    $ticket = Ticket::findOrFail($ticketId);

    $hardwareField = $this->type->typeFormField()->sole();
    $hardwareField->update(['field_label' => 'PC rinominati']);
    $hardwareField->delete();
    $this->type->typeFormField()->create([
        'field_name' => 'new_hardware',
        'field_type' => 'hardware',
        'field_label' => 'Altro campo',
        'required' => false,
        'hardware_accessory_include' => 'both',
    ]);

    $this->getJson("/api/ticket/{$ticketId}/messages")->assertOk()
        ->assertJsonPath('ticket_messages.0.webform_metadata.hardware_fields', ['PC interessati'])
        ->assertJsonPath('ticket_messages.1.message', $this->opening['description']);

    $this->getJson("/api/ticket/{$ticketId}/report")->assertOk()
        ->assertJsonPath('webform_data.Altro campo', 'Risposta originale')
        ->assertJsonPath('webform_data.Immobili', $answers['Immobili'])
        ->assertJsonPath('webform_data.PC interessati.0', fn ($value) => str_contains($value, 'Dell Latitude'));

    $filters = [
        'company_id' => $this->company->id,
        'from' => now()->subDay()->toDateString(),
        'to' => now()->toDateString(),
        'type_filter' => 'all',
    ];
    $this->getJson('/api/ticket-report/batch?'.http_build_query($filters))->assertOk()
        ->assertJsonPath('data.0.webform_data.Altro campo', 'Risposta originale')
        ->assertJsonPath('data.0.webform_data.PC interessati.0', fn ($value) => str_contains($value, 'Dell Latitude'));

    $export = new TicketsExport($filters['company_id'], $filters['from'], $filters['to']);
    $userReport = new TicketReportExport([
        'company_id' => $filters['company_id'],
        'start_date' => $filters['from'],
        'end_date' => now()->endOfDay(),
        'optional_parameters' => '{}',
    ]);
    $userExport = new UserReportExport($userReport);

    expect($export->array()[1][0][5])->toContain('Dell Latitude', 'Altro campo: Risposta originale')
        ->and($userExport->array()[1][0][7])->toContain('Dell Latitude', 'Altro campo: Risposta originale');

    $formMessage = $ticket->messages()->orderBy('id')->firstOrFail();
    $metadata = $formMessage->webform_metadata;
    $formMessage->update(['webform_metadata' => null]);

    $this->getJson("/api/ticket/{$ticketId}/report")->assertOk()
        ->assertJsonPath('webform_data.PC interessati', $answers['PC interessati'])
        ->assertJsonPath('webform_data.Altro campo', 'Risposta originale');

    $formMessage->update(['webform_metadata' => $metadata]);
    $this->type->brand->update(['logo_url' => null]);
    $closedStage = TicketStage::where('system_key', 'closed')->sole();
    $ticket->update([
        'stage_id' => $closedStage->id,
        'actual_processing_time' => 20,
        'is_billable' => false,
        'is_billing_validated' => true,
        'work_mode' => 'remote',
    ]);
    $ticket->statusUpdates()->create([
        'user_id' => $this->admin->id,
        'content' => 'Concluso',
        'type' => 'closing',
        'new_stage_id' => $closedStage->id,
    ]);
    config(['app.object_storage_method' => 'default', 'filesystems.default' => 'local']);
    Storage::fake('local');
    $report = TicketReportPdfExport::create([
        'company_id' => $this->company->id,
        'user_id' => $this->admin->id,
        'start_date' => $filters['from'],
        'end_date' => $filters['to'],
        'optional_parameters' => json_encode(['type' => 'all']),
        'file_name' => 'hardware.pdf',
        'file_path' => 'hardware.pdf',
        'send_email' => false,
    ]);
    Pdf::shouldReceive('setOptions')->once();
    Pdf::shouldReceive('loadView')->once()->withArgs(function (string $view, array $data) use ($ticketId) {
        $row = collect($data['tickets'])->firstWhere('id', $ticketId);

        return $view === 'pdf.exportpdf'
            && $row['hardwareFields'] === ['PC interessati']
            && $row['webform_data']->{'PC interessati'}[0]['make'] === 'Dell'
            && $row['webform_data']->{'Altro campo'} === 'Risposta originale';
    })->andReturnSelf();
    Pdf::shouldReceive('output')->once()->andReturn('PDF');
    (new GeneratePdfReport($report))->handle();
    expect((bool) $report->fresh()->is_generated)->toBeTrue();
});

it('reorders only the fields of the selected type and appends new fields', function () {
    $typeUrl = "/api/ticket-type-webform/{$this->type->id}";
    $first = $this->type->typeFormField()->sole();
    $second = $this->postJson('/api/ticket-type-webform', [
        'ticket_type_id' => $this->type->id,
        'field_label' => 'Note',
        'field_type' => 'textarea',
        'required' => false,
    ])->assertOk()->json('formField.id');
    $otherType = $this->type->replicate();
    $otherType->save();
    $foreign = $first->replicate(['ticket_type_id']);
    $foreign->ticket_type_id = $otherType->id;
    $foreign->save();

    $this->getJson($typeUrl)->assertJsonPath('webform.0.id', $first->id)->assertJsonPath('webform.1.id', $second);
    $this->putJson("$typeUrl/order", ['field_ids' => [$second, $foreign->id]])->assertUnprocessable();
    $this->putJson("$typeUrl/order", ['field_ids' => [$second, $second]])->assertUnprocessable();
    $this->putJson("$typeUrl/order", ['field_ids' => [$second, $first->id]])->assertNoContent();
    $this->getJson($typeUrl)->assertJsonPath('webform.0.id', $second)->assertJsonPath('webform.1.id', $first->id);

    $user = User::factory()->create(['is_admin' => false, 'is_superadmin' => false, 'password' => Hash::make('password')]);
    $user->companies()->attach($this->company);
    Sanctum::actingAs($user);
    $this->patchJson("/api/ticket-type-webform/$second", ['field_label' => 'Rinominato'])->assertForbidden();
    $this->putJson("$typeUrl/order", ['field_ids' => [$first->id, $second]])->assertForbidden();
});

it('updates field settings and preserves historical hardware when a field becomes an immobile or an option list', function () {
    $field = $this->type->typeFormField()->sole();
    $typeUrl = "/api/ticket-type-webform/{$this->type->id}";
    $fieldUrl = "/api/ticket-type-webform/{$field->id}";
    $hardwareType = HardwareType::create(['name' => fake()->uuid()]);

    $this->patchJson($fieldUrl, [
        'hardware_limit' => 3,
        'hardware_types' => [$hardwareType->id],
        'include_no_type_hardware' => false,
        'hardware_accessory_include' => 'only_accessories',
    ])->assertOk()->assertJsonPath('formField.hardware_types.0.id', $hardwareType->id);
    $revision = $this->getJson($typeUrl)->assertOk()
        ->assertJsonPath('webform.0.hardware_types.0.id', $hardwareType->id)->json('webform_revision');
    $oldOpening = $this->opening + ['webform_revision' => $revision];
    $ticketId = $this->postJson('/api/ticket', $oldOpening)->assertCreated()->json('ticket.id');

    $this->patchJson($fieldUrl, [
        'field_type' => 'property',
        'field_label' => 'Immobile',
        'property_limit' => 2,
        'property_types' => [1, 3],
        'include_no_type_property' => false,
    ])->assertOk()->assertJsonPath('formField.property_types_list', '1,3');
    expect($field->fresh()->hardwareTypes)->toBeEmpty()
        ->and($field->fresh()->hardware_limit)->toBeNull();

    $this->patchJson($fieldUrl, [
        'field_type' => 'select',
        'field_label' => 'Priorità richiesta',
        'options' => 'Ordinaria;Urgente',
        'required' => true,
        'placeholder' => 'Seleziona',
    ])->assertOk()->assertJsonPath('formField.options', 'Ordinaria;Urgente')
        ->assertJsonPath('formField.property_types_list', null)
        ->assertJsonPath('formField.property_limit', null)
        ->assertJsonPath('formField.field_name', $field->field_name);

    $this->postJson('/api/ticket', $oldOpening)->assertConflict();
    $this->getJson("/api/ticket/{$ticketId}/report")->assertOk()
        ->assertJsonPath('webform_data.PC interessati.0', fn ($value) => str_contains($value, 'Dell Latitude'));

    $this->postJson('/api/ticket', array_replace($this->opening, [
        'webform_revision' => $this->getJson($typeUrl)->json('webform_revision'),
        'messageData' => ['Priorità richiesta' => 'Urgente'],
    ]))->assertCreated();
});

it('rejects outdated webforms in structured and massive openings', function () {
    $masterType = $this->type->replicate();
    $masterType->is_master = true;
    $masterType->save();
    $masterType->slaveTypes()->attach($this->type->id, ['is_required' => true]);
    $response = $this->getJson("/api/ticket-type-webform/{$masterType->id}")->assertOk();
    $slaveRevision = $response->json('slaves_with_webforms.0.webform_revision');
    expect($slaveRevision)->toBe($this->getJson("/api/ticket-type-webform/{$this->type->id}")->json('webform_revision'));

    $field = $this->type->typeFormField()->sole();
    $this->patchJson("/api/ticket-type-webform/{$field->id}", ['field_label' => 'Computer'])->assertOk();
    $outdatedOpening = $this->opening + ['webform_revision' => $slaveRevision];

    $this->postJson('/api/ticket', array_replace($this->opening, [
        'type_id' => $masterType->id,
        'webform_revision' => $response->json('webform_revision'),
        'messageData' => [],
        'slaveTickets' => json_encode([$outdatedOpening]),
    ]))->assertConflict();
    $this->post('/api/ticketmassive', [
        'data' => json_encode($outdatedOpening + ['merge_rows' => false, 'set_stage' => false]),
        'file' => UploadedFile::fake()->createWithContent('import.csv', "Identificativo\nAUDIT-1\n"),
    ], ['Accept' => 'application/json'])->assertConflict();
    expect(Ticket::where('company_id', $this->company->id)->count())->toBe(0);
});

it('saves optional text, number and date limits and validates new ticket answers at their boundaries', function () {
    $fieldDefaults = ['ticket_type_id' => $this->type->id, 'required' => false];
    $configure = fn ($type, $label, $limits) => $this->postJson('/api/ticket-type-webform', $fieldDefaults + [
        'field_type' => $type, 'field_label' => $label, 'limits' => $limits,
    ]);

    $configure('textarea', 'Testo', ['min_length' => 5, 'max_length' => 2])
        ->assertUnprocessable()->assertJsonValidationErrors('limits.max_length');
    $configure('date', 'Giorno', ['min_date' => '2026-02-29'])
        ->assertUnprocessable()->assertJsonValidationErrors('limits.min_date');
    $configure('number', 'Misura', ['max_value' => '1e999'])
        ->assertUnprocessable()->assertJsonValidationErrors('limits.max_value');

    $textId = $configure('textarea', 'Testo', ['min_length' => 2, 'max_length' => 3])
        ->assertOk()->assertJsonPath('formField.limits.max_length', 3)->json('formField.id');
    $configure('number', 'Misura', ['min_value' => 0, 'max_value' => 2.5])
        ->assertOk()->assertJsonPath('formField.limits.min_value', 0);
    $configure('date', 'Giorno', ['min_date' => '2027-01-10', 'max_date' => '2027-01-20'])->assertOk();

    $this->patchJson("/api/ticket-type-webform/$textId", ['placeholder' => 'Annotazioni'])->assertOk()
        ->assertJsonPath('formField.limits.min_length', 2);

    $submit = fn ($answers) => $this->postJson('/api/ticket', array_replace($this->opening, ['messageData' => $answers]));
    $submit(['Testo' => 'a', 'Misura' => '-0.1', 'Giorno' => '2027-01-09'])
        ->assertUnprocessable()->assertJsonValidationErrors(['messageData.Testo', 'messageData.Misura', 'messageData.Giorno']);
    $submit(['Testo' => 'abcd', 'Misura' => '2.51', 'Giorno' => '2027-01-21'])
        ->assertUnprocessable()->assertJsonValidationErrors(['messageData.Testo', 'messageData.Misura', 'messageData.Giorno']);
    $submit(['Misura' => 'non numerico', 'Giorno' => '2027-02-30'])
        ->assertUnprocessable()->assertJsonValidationErrors(['messageData.Misura', 'messageData.Giorno']);
    $submit(['Testo' => 'è🙂', 'Misura' => '0', 'Giorno' => '2027-01-10'])->assertCreated();
    $submit(['Testo' => "è\r\n🙂", 'Misura' => '2.5', 'Giorno' => '2027-01-20'])->assertCreated();
    $submit([])->assertCreated();

    $this->patchJson("/api/ticket-type-webform/$textId", ['required' => true])->assertOk();
    $submit([])->assertUnprocessable()->assertJsonValidationErrors('messageData.Testo');
    $this->patchJson("/api/ticket-type-webform/$textId", ['field_type' => 'checkbox'])->assertOk()
        ->assertJsonPath('formField.limits', null);
});

it('validates webform limits before creating structured and massive tickets', function () {
    $this->postJson('/api/ticket-type-webform', [
        'ticket_type_id' => $this->type->id,
        'field_label' => 'Note',
        'field_type' => 'text',
        'required' => false,
        'limits' => ['max_length' => 4],
    ])->assertOk();
    $masterType = $this->type->replicate();
    $masterType->is_master = true;
    $masterType->save();
    $masterType->slaveTypes()->attach($this->type->id, ['is_required' => true]);
    $opening = array_replace($this->opening, ['messageData' => ['Note' => 'Troppo lungo']]);

    $this->postJson('/api/ticket', array_replace($this->opening, [
        'type_id' => $masterType->id,
        'messageData' => [],
        'slaveTickets' => json_encode([$opening]),
    ]))->assertUnprocessable()->assertJsonValidationErrors('slaveTickets.0.messageData.Note');
    $this->post('/api/ticketmassive', [
        'data' => json_encode($opening + ['merge_rows' => false, 'set_stage' => false]),
        'file' => UploadedFile::fake()->createWithContent('import.csv', "Identificativo\nAUDIT-1\n"),
    ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('messageData.Note');
    expect(Ticket::where('company_id', $this->company->id)->count())->toBe(0);
});
