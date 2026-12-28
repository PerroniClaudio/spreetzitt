<?php

use App\Exports\TicketsExport;
use App\Exports\UserReportExport;
use App\Jobs\GeneratePdfReport;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Hardware;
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
