<?php

use App\Models\Brand;
use App\Models\Company;
use App\Models\Group;
use App\Models\TicketType;
use App\Models\TicketTypeCategory;
use App\Models\TypeFormFields;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    Sanctum::actingAs(User::factory()->create(['is_admin' => true, 'password' => Hash::make('password')]));
    $this->source = Company::factory()->create();
    $this->destination = Company::factory()->create();
    $this->types = TicketType::factory()->state([
        'company_id' => $this->source->id,
        'ticket_type_category_id' => TicketTypeCategory::factory()->create()->id,
        'brand_id' => Brand::factory()->create()->id,
    ]);
    $this->importUrl = "/api/companies/{$this->destination->id}/ticket-types/import-from/{$this->source->id}";
});

it('preserves required and optional links between the newly imported ticket types', function () {
    $master = $this->types->create(['is_master' => true, 'it_referer_limited' => true]);
    $required = $this->types->create(['it_referer_limited' => true]);
    $project = $this->types->create(['is_project' => true]);
    $scheduling = $this->types->create(['is_scheduling' => true]);
    $existing = $this->types->create(['company_id' => $this->destination->id, 'name' => $required->name]);
    $group = Group::create(['name' => fake()->unique()->word()]);
    $required->groups()->attach($group->id);
    TypeFormFields::factory()->for($required, 'ticketType')->create(['field_label' => 'Riferimento']);
    $sourceLinks = [
        $required->id => ['is_required' => true],
        $project->id => ['is_required' => false],
    ];
    $master->slaveTypes()->attach($sourceLinks);

    $this->postJson($this->importUrl)->assertOk();

    $copies = $this->destination->ticketTypes()->whereKeyNot($existing->id)->get()->keyBy('name');
    $masterCopy = $copies[$master->name];
    $requiredCopy = $copies[$required->name];
    $projectCopy = $copies[$project->name];
    $schedulingCopy = $copies[$scheduling->name];

    expect($copies)->toHaveCount(4)
        ->and((bool) $masterCopy->is_master)->toBeTrue()
        ->and((bool) $masterCopy->it_referer_limited)->toBeTrue()
        ->and((bool) $projectCopy->is_project)->toBeTrue()
        ->and((bool) $schedulingCopy->is_scheduling)->toBeTrue()
        ->and($schedulingCopy->slaveTypes()->count())->toBe(0)
        ->and($requiredCopy->groups->modelKeys())->toBe([$group->id])
        ->and($master->slaveTypes->modelKeys())->toEqualCanonicalizing(array_keys($sourceLinks));

    $webforms = $this->getJson("/api/ticket-type-webform/{$masterCopy->id}")->assertOk()
        ->assertJsonCount(2, 'slaves_with_webforms');
    $links = collect($webforms->json('slaves_with_webforms'))->keyBy('id');
    expect((bool) $links[$requiredCopy->id]['pivot']['is_required'])->toBeTrue()
        ->and((bool) $links[$projectCopy->id]['pivot']['is_required'])->toBeFalse()
        ->and($links[$requiredCopy->id]['type_form_field'][0]['field_label'])->toBe('Riferimento');

    $this->postJson('/api/ticket', [
        'company' => $this->destination->id,
        'type_id' => $masterCopy->id,
        'referer_it' => auth()->id(),
        'description' => 'Apertura operazione strutturata importata',
        'slaveTickets' => json_encode([['type_id' => $projectCopy->id]]),
    ])->assertBadRequest()
        ->assertJsonPath('message', 'Dati mancanti o incompleti per i ticket collegati. 1 di 1');
});

it('excludes links to ticket types outside the import', function () {
    $master = $this->types->create(['is_master' => true]);
    $external = $this->types->create(['company_id' => $this->destination->id]);
    $master->slaveTypes()->attach($external->id, ['is_required' => true]);

    $this->postJson($this->importUrl)->assertOk();

    $copy = $this->destination->ticketTypes()->where('is_master', true)->sole();
    expect($copy->slaveTypes()->count())->toBe(0);
});

it('rolls back the import when copying the form fails', function () {
    $type = $this->types->create();
    TypeFormFields::factory()->for($type, 'ticketType')->create();
    Event::listen('eloquent.creating: '.TypeFormFields::class, function () {
        throw new RuntimeException('Errore di test durante la copia del modulo');
    });

    $this->postJson($this->importUrl)->assertServerError();

    expect($this->destination->ticketTypes()->count())->toBe(0);
});
