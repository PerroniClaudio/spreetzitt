<?php

use App\Models\Company;
use App\Models\Hardware;
use App\Models\Software;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, DatabaseTransactions::class);

it('allows a company admin to create hardware only for assignable users in their company', function () {
    $company = Company::factory()->create();
    $otherCompany = Company::factory()->create();
    $companyAdmin = User::factory()->create(['is_company_admin' => true, 'password' => Hash::make('password')]);
    $companyUser = User::factory()->create(['password' => Hash::make('password')]);
    $supportAdmin = User::factory()->create(['is_admin' => true, 'password' => Hash::make('password')]);
    $otherCompanyAdmin = User::factory()->create(['is_company_admin' => true, 'password' => Hash::make('password')]);
    $externalUser = User::factory()->create(['password' => Hash::make('password')]);

    $companyAdmin->companies()->attach($company);
    $companyUser->companies()->attach($company);
    $supportAdmin->companies()->attach($company);
    $otherCompanyAdmin->companies()->attach($otherCompany);
    $externalUser->companies()->attach($otherCompany);
    Sanctum::actingAs($companyAdmin);

    $payload = [
        'make' => 'Acme',
        'model' => 'Notebook',
        'serial_number' => 'COMPANY-ADMIN-HW-'.uniqid(),
        'is_accessory' => false,
        'is_exclusive_use' => false,
        'status_at_purchase' => 'new',
        'status' => 'original_condition',
        'position' => 'company',
        'support_label' => 'LABEL-'.uniqid(),
        'company_id' => $company->id,
        'users' => [$companyUser->id],
        'responsible_user_id' => $companyAdmin->id,
    ];

    $hardwareId = $this->postJson('/api/hardware', $payload)
        ->assertCreated()
        ->assertJsonPath('hardware.company_id', $company->id)
        ->json('hardware.id');

    expect(Hardware::findOrFail($hardwareId)->users()->first()->pivot->responsible_user_id)
        ->toBe($companyAdmin->id);

    $this->postJson('/api/hardware', $payload)
        ->assertConflict()
        ->assertJsonPath('message', 'Esiste già un hardware con seriale '.$payload['serial_number'].'.');

    $this->postJson('/api/hardware', [...$payload, 'serial_number' => 'INVALID-RESPONSIBLE-'.uniqid(), 'responsible_user_id' => $otherCompanyAdmin->id])
        ->assertUnprocessable();

    $this->postJson('/api/hardware', [...$payload, 'serial_number' => 'ADMIN-'.uniqid(), 'users' => [$supportAdmin->id]])
        ->assertBadRequest();

    $this->postJson('/api/hardware', [...$payload, 'serial_number' => 'EXTERNAL-'.uniqid(), 'users' => [$externalUser->id]])
        ->assertBadRequest();

    $this->postJson('/api/hardware', [...$payload, 'serial_number' => 'OTHER-'.uniqid(), 'company_id' => $otherCompany->id, 'users' => []])
        ->assertForbidden();

    $this->getJson("/api/companies/{$company->id}/allusers")
        ->assertOk()
        ->assertJsonFragment(['id' => $companyUser->id])
        ->assertJsonMissing(['id' => $supportAdmin->id]);

    $softwarePayload = [
        'vendor' => 'Acme',
        'product_name' => 'Company Suite',
        'company_asset_number' => 'SOFTWARE-'.uniqid(),
        'is_exclusive_use' => false,
        'status' => 'active',
        'company_id' => $company->id,
        'users' => [$companyUser->id],
        'responsible_user_id' => $companyAdmin->id,
    ];

    $softwareId = $this->postJson('/api/software', $softwarePayload)
        ->assertCreated()
        ->assertJsonPath('software.company_id', $company->id)
        ->json('software.id');

    expect(Software::findOrFail($softwareId)->users()->first()->pivot->responsible_user_id)
        ->toBe($companyAdmin->id);

    $this->postJson('/api/software', $softwarePayload)
        ->assertConflict()
        ->assertJsonPath('message', 'Esiste già un software con cespite aziendale '.$softwarePayload['company_asset_number'].'.');

    $this->postJson('/api/software', [...$softwarePayload, 'company_asset_number' => 'INVALID-RESPONSIBLE-'.uniqid(), 'responsible_user_id' => $otherCompanyAdmin->id])
        ->assertUnprocessable();

    $this->postJson('/api/software', [...$softwarePayload, 'company_asset_number' => 'SOFTWARE-ADMIN-'.uniqid(), 'users' => [$supportAdmin->id]])
        ->assertBadRequest();

    $this->postJson('/api/software', [...$softwarePayload, 'company_asset_number' => 'SOFTWARE-OTHER-'.uniqid(), 'company_id' => $otherCompany->id, 'users' => []])
        ->assertForbidden();

    $assignmentPayload = [
        'company_id' => $company->id,
        'users' => [$supportAdmin->id],
        'responsible_user_id' => $companyAdmin->id,
    ];

    $this->patchJson("/api/hardware-users/{$hardwareId}", $assignmentPayload)
        ->assertBadRequest();

    $this->patchJson("/api/software-users/{$softwareId}", $assignmentPayload)
        ->assertBadRequest();

    Hardware::findOrFail($hardwareId)->users()->attach($supportAdmin->id, [
        'created_by' => $supportAdmin->id,
        'responsible_user_id' => $supportAdmin->id,
    ]);
    Software::findOrFail($softwareId)->users()->attach($supportAdmin->id, [
        'created_by' => $supportAdmin->id,
        'responsible_user_id' => $supportAdmin->id,
    ]);

    $hardwareUsers = collect($this->getJson('/api/hardware-list')->assertOk()->json('hardwareList'))
        ->firstWhere('id', $hardwareId)['users'];
    $softwareUsers = collect($this->getJson('/api/software-list')->assertOk()->json('softwareList'))
        ->firstWhere('id', $softwareId)['users'];

    expect(collect($hardwareUsers)->pluck('id'))->not->toContain($supportAdmin->id)
        ->and(collect($softwareUsers)->pluck('id'))->not->toContain($supportAdmin->id);

    Hardware::findOrFail($hardwareId)->users()->detach($supportAdmin->id);
    Software::findOrFail($softwareId)->users()->detach($supportAdmin->id);

    $validAssignmentPayload = [
        'company_id' => $company->id,
        'users' => [$companyUser->id],
        'responsible_user_id' => $companyAdmin->id,
    ];

    $this->patchJson("/api/hardware-users/{$hardwareId}", $validAssignmentPayload)
        ->assertOk();
    $this->patchJson("/api/software-users/{$softwareId}", $validAssignmentPayload)
        ->assertOk();

    $emptyAssignmentPayload = [
        'company_id' => $company->id,
        'users' => [],
        'responsible_user_id' => null,
    ];

    $this->patchJson("/api/hardware-users/{$hardwareId}", $emptyAssignmentPayload)
        ->assertOk();
    $this->patchJson("/api/software-users/{$softwareId}", $emptyAssignmentPayload)
        ->assertOk();

    $this->deleteJson("/api/hardware/{$hardwareId}")
        ->assertOk();
    $this->deleteJson("/api/hardware-trashed/{$hardwareId}")
        ->assertForbidden();
    $this->postJson("/api/hardware-restore/{$hardwareId}")
        ->assertOk();

    $this->deleteJson("/api/software/{$softwareId}")
        ->assertOk();
    $this->deleteJson("/api/software-trashed/{$softwareId}")
        ->assertForbidden();
    $this->postJson("/api/software-restore/{$softwareId}")
        ->assertOk();

    $otherHardware = Hardware::query()->create([
        'make' => 'External',
        'model' => 'Notebook',
        'serial_number' => 'EXTERNAL-DELETE-'.uniqid(),
        'company_asset_number' => 'EXTERNAL-ASSET-'.uniqid(),
        'company_id' => $otherCompany->id,
        'is_exclusive_use' => false,
        'status_at_purchase' => 'new',
        'status' => 'original_condition',
        'position' => 'company',
    ]);
    $otherSoftware = Software::query()->create([
        'vendor' => 'External',
        'product_name' => 'Suite',
        'company_asset_number' => 'EXTERNAL-SOFTWARE-'.uniqid(),
        'company_id' => $otherCompany->id,
        'is_exclusive_use' => false,
        'status' => 'active',
    ]);

    $this->deleteJson("/api/hardware/{$otherHardware->id}")
        ->assertForbidden();
    $this->deleteJson("/api/software/{$otherSoftware->id}")
        ->assertForbidden();
});

it('allows an admin to select an admin as the responsible user when creating hardware', function () {
    $company = Company::factory()->create();
    $admin = User::factory()->create(['is_admin' => true, 'password' => Hash::make('password')]);
    $companyAdmin = User::factory()->create(['is_company_admin' => true, 'password' => Hash::make('password')]);
    $companyUser = User::factory()->create(['password' => Hash::make('password')]);

    $companyAdmin->companies()->attach($company);
    $companyUser->companies()->attach($company);
    Sanctum::actingAs($admin);

    $this->getJson("/api/companies/{$company->id}/admins")
        ->assertOk()
        ->assertJsonFragment(['id' => $admin->id])
        ->assertJsonFragment(['id' => $companyAdmin->id]);

    $hardwareId = $this->postJson('/api/hardware', [
        'make' => 'Acme',
        'model' => 'Notebook',
        'serial_number' => 'ADMIN-RESPONSIBLE-'.uniqid(),
        'is_accessory' => false,
        'is_exclusive_use' => false,
        'status_at_purchase' => 'new',
        'status' => 'original_condition',
        'position' => 'company',
        'support_label' => 'LABEL-'.uniqid(),
        'company_id' => $company->id,
        'users' => [$companyUser->id],
        'responsible_user_id' => $admin->id,
    ])
        ->assertCreated()
        ->json('hardware.id');

    expect(Hardware::findOrFail($hardwareId)->users()->first()->pivot->responsible_user_id)
        ->toBe($admin->id);

    $softwareId = $this->postJson('/api/software', [
        'vendor' => 'Acme',
        'product_name' => 'Admin Suite',
        'company_asset_number' => 'ADMIN-SOFTWARE-'.uniqid(),
        'is_exclusive_use' => false,
        'status' => 'active',
        'company_id' => $company->id,
        'users' => [$companyUser->id],
        'responsible_user_id' => $admin->id,
    ])
        ->assertCreated()
        ->json('software.id');

    expect(Software::findOrFail($softwareId)->users()->first()->pivot->responsible_user_id)
        ->toBe($admin->id);
});

it('keeps hardware assignments unchanged when updating only hardware data', function () {
    $company = Company::factory()->create();
    $admin = User::factory()->create(['is_admin' => true, 'password' => Hash::make('password')]);
    $responsibleUser = User::factory()->create(['is_company_admin' => true, 'password' => Hash::make('password')]);
    $assignedUser = User::factory()->create(['password' => Hash::make('password')]);

    $responsibleUser->companies()->attach($company);
    $assignedUser->companies()->attach($company);

    $hardware = Hardware::query()->create([
        'make' => 'Acme',
        'model' => 'Notebook',
        'serial_number' => 'DATA-UPDATE-'.uniqid(),
        'company_asset_number' => 'ASSET-'.uniqid(),
        'company_id' => $company->id,
        'is_exclusive_use' => false,
        'status_at_purchase' => 'new',
        'status' => 'original_condition',
        'position' => 'company',
    ]);

    $hardware->users()->attach($assignedUser->id, [
        'created_by' => $admin->id,
        'responsible_user_id' => $responsibleUser->id,
    ]);

    Sanctum::actingAs($admin);

    $this->patchJson("/api/hardware/{$hardware->id}", [
        'make' => 'Acme Updated',
        'model' => $hardware->model,
        'serial_number' => $hardware->serial_number,
        'is_accessory' => false,
        'is_exclusive_use' => false,
        'status_at_purchase' => $hardware->status_at_purchase,
        'status' => $hardware->status,
        'position' => $hardware->position,
        'company_asset_number' => $hardware->company_asset_number,
        'support_label' => $hardware->support_label,
        'purchase_date' => $hardware->purchase_date,
        'hardware_type_id' => $hardware->hardware_type_id,
        'ownership_type' => $hardware->ownership_type,
        'ownership_type_note' => $hardware->ownership_type_note,
        'notes' => $hardware->notes,
    ])->assertCreated();

    $assignedHardwareUser = $hardware->fresh()->users()->whereKey($assignedUser->id)->first();

    expect($assignedHardwareUser)->not->toBeNull()
        ->and($assignedHardwareUser->pivot->responsible_user_id)->toBe($responsibleUser->id);
});

it('keeps software assignments unchanged when updating only software data', function () {
    $company = Company::factory()->create();
    $admin = User::factory()->create(['is_admin' => true, 'password' => Hash::make('password')]);
    $responsibleUser = User::factory()->create(['is_company_admin' => true, 'password' => Hash::make('password')]);
    $assignedUser = User::factory()->create(['password' => Hash::make('password')]);

    $responsibleUser->companies()->attach($company);
    $assignedUser->companies()->attach($company);

    $software = Software::query()->create([
        'vendor' => 'Acme',
        'product_name' => 'Suite',
        'company_asset_number' => 'SOFTWARE-ASSET-'.uniqid(),
        'company_id' => $company->id,
        'is_exclusive_use' => false,
        'status' => 'active',
    ]);

    $software->users()->attach($assignedUser->id, [
        'created_by' => $admin->id,
        'responsible_user_id' => $responsibleUser->id,
    ]);

    Sanctum::actingAs($admin);

    $this->patchJson("/api/software/{$software->id}", [
        'vendor' => 'Acme Updated',
        'product_name' => $software->product_name,
        'version' => $software->version,
        'activation_key' => $software->activation_key,
        'company_asset_number' => $software->company_asset_number,
        'is_exclusive_use' => false,
        'license_type' => $software->license_type,
        'max_installations' => $software->max_installations,
        'purchase_date' => $software->purchase_date,
        'expiration_date' => $software->expiration_date,
        'support_expiration_date' => $software->support_expiration_date,
        'status' => $software->status,
        'notes' => $software->notes,
        'company_id' => $software->company_id,
        'software_type_id' => $software->software_type_id,
    ])->assertOk();

    $assignedSoftwareUser = $software->fresh()->users()->whereKey($assignedUser->id)->first();

    expect($assignedSoftwareUser)->not->toBeNull()
        ->and($assignedSoftwareUser->pivot->responsible_user_id)->toBe($responsibleUser->id);
});

it('allows a company admin to view trashed assets only for their company', function () {
    $company = Company::factory()->create();
    $otherCompany = Company::factory()->create();
    $companyAdmin = User::factory()->create([
        'is_company_admin' => true,
        'password' => Hash::make('password'),
    ]);

    $companyAdmin->companies()->attach($company);
    Sanctum::actingAs($companyAdmin);

    $companyHardware = Hardware::query()->create([
        'make' => 'Acme',
        'model' => 'Notebook',
        'serial_number' => 'COMPANY-TRASHED-'.uniqid(),
        'company_asset_number' => 'COMPANY-ASSET-'.uniqid(),
        'company_id' => $company->id,
        'is_exclusive_use' => false,
        'status_at_purchase' => 'new',
        'status' => 'original_condition',
        'position' => 'company',
    ]);
    $otherHardware = Hardware::query()->create([
        'make' => 'External',
        'model' => 'Notebook',
        'serial_number' => 'OTHER-TRASHED-'.uniqid(),
        'company_asset_number' => 'OTHER-ASSET-'.uniqid(),
        'company_id' => $otherCompany->id,
        'is_exclusive_use' => false,
        'status_at_purchase' => 'new',
        'status' => 'original_condition',
        'position' => 'company',
    ]);
    $companyHardware->delete();
    $otherHardware->delete();

    $companySoftware = Software::query()->create([
        'vendor' => 'Acme',
        'product_name' => 'Company Suite',
        'company_asset_number' => 'COMPANY-SOFTWARE-'.uniqid(),
        'company_id' => $company->id,
        'is_exclusive_use' => false,
        'status' => 'active',
    ]);
    $otherSoftware = Software::query()->create([
        'vendor' => 'External',
        'product_name' => 'External Suite',
        'company_asset_number' => 'OTHER-SOFTWARE-'.uniqid(),
        'company_id' => $otherCompany->id,
        'is_exclusive_use' => false,
        'status' => 'active',
    ]);
    $companySoftware->delete();
    $otherSoftware->delete();

    $this->getJson('/api/hardware-list-full')
        ->assertOk()
        ->assertJsonFragment(['id' => $companyHardware->id])
        ->assertJsonMissing(['id' => $otherHardware->id]);

    $this->getJson('/api/software-list-full')
        ->assertOk()
        ->assertJsonFragment(['id' => $companySoftware->id])
        ->assertJsonMissing(['id' => $otherSoftware->id]);

    $this->getJson('/api/hardware-list-full?company_id='.$otherCompany->id)
        ->assertOk()
        ->assertJsonFragment(['id' => $companyHardware->id])
        ->assertJsonMissing(['id' => $otherHardware->id]);

    $this->getJson('/api/software-list-full?company_id='.$otherCompany->id)
        ->assertOk()
        ->assertJsonFragment(['id' => $companySoftware->id])
        ->assertJsonMissing(['id' => $otherSoftware->id]);

    $supportAdmin = User::factory()->create([
        'is_admin' => true,
        'password' => Hash::make('password'),
    ]);
    Sanctum::actingAs($supportAdmin);

    $this->getJson('/api/hardware-list-full')
        ->assertOk()
        ->assertJsonFragment(['id' => $companyHardware->id])
        ->assertJsonFragment(['id' => $otherHardware->id]);

    $this->getJson('/api/software-list-full')
        ->assertOk()
        ->assertJsonFragment(['id' => $companySoftware->id])
        ->assertJsonFragment(['id' => $otherSoftware->id]);
});

it('allows a company admin to view the detail of deleted hardware in their company', function () {
    $company = Company::factory()->create();
    $otherCompany = Company::factory()->create();
    $companyAdmin = User::factory()->create([
        'is_company_admin' => true,
        'password' => Hash::make('password'),
    ]);

    $companyAdmin->companies()->attach($company);
    Sanctum::actingAs($companyAdmin);

    $hardware = Hardware::query()->create([
        'make' => 'Acme',
        'model' => 'Notebook',
        'serial_number' => 'DETAIL-TRASHED-'.uniqid(),
        'company_asset_number' => 'DETAIL-ASSET-'.uniqid(),
        'company_id' => $company->id,
        'is_exclusive_use' => false,
        'status_at_purchase' => 'new',
        'status' => 'original_condition',
        'position' => 'company',
    ]);
    $otherHardware = Hardware::query()->create([
        'make' => 'External',
        'model' => 'Notebook',
        'serial_number' => 'OTHER-DETAIL-TRASHED-'.uniqid(),
        'company_asset_number' => 'OTHER-DETAIL-ASSET-'.uniqid(),
        'company_id' => $otherCompany->id,
        'is_exclusive_use' => false,
        'status_at_purchase' => 'new',
        'status' => 'original_condition',
        'position' => 'company',
    ]);
    $hardware->delete();
    $otherHardware->delete();

    $this->getJson('/api/hardware/'.$hardware->id)
        ->assertOk()
        ->assertJsonPath('hardware.id', $hardware->id)
        ->assertJsonPath('hardware.deleted_at', $hardware->deleted_at->toJSON());

    $this->getJson('/api/hardware/'.$otherHardware->id)
        ->assertForbidden();
});

it('gives support admins with both roles the full hardware list and assigned users', function () {
    $company = Company::factory()->create();
    $otherCompany = Company::factory()->create();
    $admin = User::factory()->create(['is_admin' => true, 'is_company_admin' => true, 'password' => Hash::make('password')]);
    $superadmin = User::factory()->create(['is_admin' => true, 'is_superadmin' => true, 'password' => Hash::make('password')]);
    $companyUser = User::factory()->create(['password' => Hash::make('password')]);
    $admin->companies()->attach($company);

    $hardware = Hardware::query()->create([
        'make' => 'Acme', 'model' => 'Notebook',
        'serial_number' => 'DUAL-ROLE-'.uniqid(),
        'company_asset_number' => 'DUAL-ASSET-'.uniqid(),
        'company_id' => $company->id, 'is_exclusive_use' => false,
        'status_at_purchase' => 'new', 'status' => 'original_condition', 'position' => 'company',
    ]);
    $otherHardware = Hardware::query()->create([
        'make' => 'Acme', 'model' => 'Notebook',
        'serial_number' => 'DUAL-ROLE-OTHER-'.uniqid(),
        'company_asset_number' => 'DUAL-ASSET-OTHER-'.uniqid(),
        'company_id' => $otherCompany->id, 'is_exclusive_use' => false,
        'status_at_purchase' => 'new', 'status' => 'original_condition', 'position' => 'company',
    ]);
    $hardware->users()->attach([$admin->id, $superadmin->id, $companyUser->id], [
        'created_by' => $admin->id, 'responsible_user_id' => $admin->id,
    ]);
    $otherHardware->delete();
    Sanctum::actingAs($admin);

    $list = collect($this->getJson('/api/hardware-list-full')->assertOk()->json('hardwareList'));
    expect($list->pluck('id'))->toContain($hardware->id, $otherHardware->id)
        ->and(collect($list->firstWhere('id', $hardware->id)['users'])->pluck('id'))
        ->toContain($admin->id, $superadmin->id, $companyUser->id);

    $users = collect($this->getJson('/api/hardware/'.$hardware->id)->assertOk()->json('hardware.users'))->pluck('id');
    expect($users)->toContain($admin->id, $superadmin->id, $companyUser->id);

    $companyAdmin = User::factory()->create(['is_company_admin' => true, 'password' => Hash::make('password')]);
    $companyAdmin->companies()->attach($company);
    Sanctum::actingAs($companyAdmin);
    $companyList = collect($this->getJson('/api/hardware-list-full')->assertOk()->json('hardwareList'));
    expect($companyList->pluck('id'))->toContain($hardware->id)->not->toContain($otherHardware->id)
        ->and(collect($companyList->firstWhere('id', $hardware->id)['users'])->pluck('id'))
        ->toContain($companyUser->id)->not->toContain($admin->id, $superadmin->id);
    $companyUsers = collect($this->getJson('/api/hardware/'.$hardware->id)->assertOk()->json('hardware.users'))->pluck('id');
    expect($companyUsers)->toContain($companyUser->id)->not->toContain($admin->id, $superadmin->id);
});

it('allows a support admin with both roles to select and assign an admin belonging to the hardware company', function () {
    $company = Company::factory()->create();
    $otherCompany = Company::factory()->create();
    $actor = User::factory()->create(['is_admin' => true, 'is_company_admin' => true, 'password' => Hash::make('password')]);
    $assignedAdmin = User::factory()->create(['is_admin' => true, 'is_company_admin' => true, 'password' => Hash::make('password')]);
    $externalAdmin = User::factory()->create(['is_admin' => true, 'password' => Hash::make('password')]);
    $disabledAdmin = User::factory()->create(['is_admin' => true, 'is_deleted' => true, 'password' => Hash::make('password')]);
    $actor->companies()->attach($company);
    $assignedAdmin->companies()->attach($company);
    $externalAdmin->companies()->attach($otherCompany);
    $disabledAdmin->companies()->attach($company);

    $hardware = Hardware::query()->create([
        'make' => 'Acme', 'model' => 'Notebook', 'serial_number' => 'ASSIGN-ADMIN-'.uniqid(),
        'company_asset_number' => 'ASSIGN-ASSET-'.uniqid(), 'company_id' => $company->id,
        'is_exclusive_use' => false, 'status_at_purchase' => 'new',
        'status' => 'original_condition', 'position' => 'company',
    ]);
    Sanctum::actingAs($actor);

    $users = collect($this->getJson('/api/companies/'.$company->id.'/allusers')->assertOk()->json('users'))->pluck('id');
    expect($users)->toContain($actor->id, $assignedAdmin->id)
        ->not->toContain($externalAdmin->id, $disabledAdmin->id);

    $this->patchJson('/api/hardware/'.$hardware->id, [
        'make' => $hardware->make, 'model' => $hardware->model,
        'serial_number' => $hardware->serial_number, 'company_asset_number' => $hardware->company_asset_number,
        'company_id' => $company->id, 'is_exclusive_use' => false,
        'status_at_purchase' => 'new', 'status' => 'original_condition', 'position' => 'company',
        'users' => [$assignedAdmin->id],
    ])->assertCreated();
    expect($hardware->fresh()->users()->pluck('users.id'))->toContain($assignedAdmin->id);

    $this->patchJson('/api/hardware-users/'.$hardware->id, [
        'company_id' => $company->id,
        'users' => [$assignedAdmin->id],
        'responsible_user_id' => $actor->id,
    ])->assertOk();
    $this->patchJson('/api/hardware-users/'.$hardware->id, [
        'company_id' => $company->id,
        'users' => [$externalAdmin->id],
        'responsible_user_id' => $actor->id,
    ])->assertBadRequest();

    $this->patchJson('/api/user-hardware/'.$assignedAdmin->id, ['hardware' => []])->assertOk();
    $this->patchJson('/api/user-hardware/'.$assignedAdmin->id, ['hardware' => [$hardware->id]])->assertOk();
    expect($hardware->fresh()->users()->pluck('users.id'))->toContain($assignedAdmin->id);

    $companyAdmin = User::factory()->create(['is_company_admin' => true, 'password' => Hash::make('password')]);
    $companyAdmin->companies()->attach($company);
    Sanctum::actingAs($companyAdmin);
    $companyUsers = collect($this->getJson('/api/companies/'.$company->id.'/allusers')->assertOk()->json('users'))->pluck('id');
    expect($companyUsers)->toContain($companyAdmin->id)->not->toContain($assignedAdmin->id);
    $this->patchJson('/api/user-hardware/'.$assignedAdmin->id, ['hardware' => [$hardware->id]])->assertForbidden();
    $this->patchJson('/api/hardware-users/'.$hardware->id, [
        'company_id' => $company->id,
        'users' => [$assignedAdmin->id],
        'responsible_user_id' => $companyAdmin->id,
    ])->assertBadRequest();
});
