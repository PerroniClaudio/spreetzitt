<?php

use App\Models\BillableValueCause;
use App\Models\TicketCause;
use App\Models\User;
use App\Support\RejectedCause;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, DatabaseTransactions::class);

it('reuses and restores the reserved cause', function (string $model) {
    $cause = RejectedCause::resolve($model);
    expect(RejectedCause::resolve($model)->id)->toBe($cause->id);

    $cause->delete();
    $restored = RejectedCause::resolve($model);
    expect($restored->id)->toBe($cause->id)->and($restored->trashed())->toBeFalse();
})->with([[TicketCause::class], [BillableValueCause::class]]);

it('protects reserved causes from changes and deletion through the API', function (string $model, string $endpoint) {
    $admin = User::factory()->create(['is_admin' => true, 'is_superadmin' => true, 'password' => Hash::make('password')]);
    Sanctum::actingAs($admin);
    $cause = RejectedCause::resolve($model);

    $this->putJson("/api/{$endpoint}/{$cause->id}", ['name' => 'Altro'])->assertUnprocessable();
    $this->deleteJson("/api/{$endpoint}/{$cause->id}")->assertUnprocessable();
    $this->deleteJson("/api/{$endpoint}/{$cause->id}/force")->assertUnprocessable();
    $this->postJson("/api/{$endpoint}", ['name' => ' rifiutato '])->assertUnprocessable();
    expect($cause->fresh()->name)->toBe($cause->name);
})->with([
    [TicketCause::class, 'ticket-causes'],
    [BillableValueCause::class, 'billable-value-causes'],
]);

it('rejects duplicate names including disabled causes', function (string $model, string $endpoint) {
    $admin = User::factory()->create(['is_admin' => true, 'is_superadmin' => true, 'password' => Hash::make('password')]);
    Sanctum::actingAs($admin);
    $name = 'Causa test '.uniqid();
    $cause = $model::create(['name' => $name]);
    $cause->delete();

    $this->postJson("/api/{$endpoint}", ['name' => $name])->assertUnprocessable()->assertJsonValidationErrors('name');
    $other = $model::create(['name' => $name.' altra']);
    $this->putJson("/api/{$endpoint}/{$other->id}", ['name' => $name])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->putJson("/api/{$endpoint}/{$other->id}", ['name' => $other->name])->assertOk();
})->with([
    [TicketCause::class, 'ticket-causes'],
    [BillableValueCause::class, 'billable-value-causes'],
]);
