<?php

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');
    Schema::create('users', function (Blueprint $table) {
        $table->id(); $table->string('email')->nullable(); $table->boolean('is_admin')->default(false);
        $table->boolean('is_superadmin')->default(false); $table->boolean('is_company_admin')->default(false); $table->timestamps();
    });
    Schema::create('companies', function (Blueprint $table) { $table->id(); $table->string('data_owner_email')->nullable(); });
    Schema::create('company_user', function (Blueprint $table) { $table->integer('company_id'); $table->integer('user_id'); });
    Schema::create('tickets', function (Blueprint $table) { $table->id(); $table->integer('company_id'); $table->integer('user_id'); $table->integer('referer_id')->nullable(); $table->timestamps(); });
    Schema::create('ticket_assignment_history_records', function (Blueprint $table) { $table->integer('ticket_id'); $table->integer('admin_user_id'); });
    Schema::create('ticket_files', function (Blueprint $table) {
        $table->id(); $table->integer('ticket_id'); $table->integer('user_id')->nullable(); $table->string('filename');
        $table->boolean('is_deleted')->default(false); $table->timestamps();
    });
    DB::table('companies')->insert([['id' => 1], ['id' => 2]]);
    $this->owner = User::create(['email' => 'owner@example.test']);
    $this->other = User::create(['email' => 'other@example.test']);
    $this->companyAdmin = User::create(['email' => 'admin@example.test', 'is_company_admin' => true]);
    $this->outsideAdmin = User::create(['email' => 'outside@example.test', 'is_company_admin' => true]);
    $this->admin = User::create(['email' => 'staff@example.test', 'is_admin' => true]);
    foreach ([$this->owner, $this->other, $this->companyAdmin] as $user) {
        DB::table('company_user')->insert(['company_id' => 1, 'user_id' => $user->id]);
    }
    DB::table('company_user')->insert(['company_id' => 2, 'user_id' => $this->outsideAdmin->id]);
    $this->ticket = DB::table('tickets')->insertGetId(['company_id' => 1, 'user_id' => $this->owner->id]);
    $this->file = DB::table('ticket_files')->insertGetId(['ticket_id' => $this->ticket, 'user_id' => $this->owner->id, 'filename' => 'test.pdf']);
});

afterEach(fn () => DB::disconnect('sqlite'));

it('allows an owner to soft delete and staff to recover an attachment', function () {
    Sanctum::actingAs($this->owner);
    $this->postJson("/api/ticket/file/{$this->file}/delete")->assertOk();
    $this->assertDatabaseHas('ticket_files', ['id' => $this->file, 'is_deleted' => 1]);
    $this->getJson("/api/ticket/{$this->ticket}/files")->assertOk()->assertJsonCount(0, 'files');
    Sanctum::actingAs($this->admin);
    $this->getJson("/api/ticket/{$this->ticket}/files")->assertOk()->assertJsonCount(1, 'files');
    $this->postJson("/api/ticket/file/{$this->file}/recover")->assertOk();
    $this->assertDatabaseHas('ticket_files', ['id' => $this->file, 'is_deleted' => 0]);
});

it('limits deletion of other users files to the ticket company administrator', function () {
    DB::table('ticket_files')->where('id', $this->file)->update(['user_id' => $this->other->id]);
    Sanctum::actingAs($this->owner);
    $this->getJson("/api/ticket/{$this->ticket}/files")->assertOk()->assertJsonPath('files.0.can_delete', false);
    $this->postJson("/api/ticket/file/{$this->file}/delete")->assertForbidden();
    Sanctum::actingAs($this->outsideAdmin);
    $this->postJson("/api/ticket/file/{$this->file}/delete")->assertForbidden();
    Sanctum::actingAs($this->companyAdmin);
    $this->getJson("/api/ticket/{$this->ticket}/files")->assertOk()->assertJsonPath('files.0.can_delete', true);
    $this->postJson("/api/ticket/file/{$this->file}/delete")->assertOk();
});


it('prevents company administrators from deleting staff or unknown uploads', function () {
    Sanctum::actingAs($this->companyAdmin);
    foreach ([$this->admin->id, null] as $uploaderId) {
        DB::table('ticket_files')->where('id', $this->file)->update(['user_id' => $uploaderId]);
        $this->getJson("/api/ticket/{$this->ticket}/files")->assertOk()->assertJsonPath('files.0.can_delete', false);
        $this->postJson("/api/ticket/file/{$this->file}/delete")->assertForbidden();
        $this->assertDatabaseHas('ticket_files', ['id' => $this->file, 'is_deleted' => 0]);
    }
});
