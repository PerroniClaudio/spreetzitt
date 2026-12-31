<?php

use App\Jobs\GeneratePdfProjectReport;
use App\Jobs\GeneratePdfReport;
use App\Models\ProjectReportPdfExport;
use App\Models\TicketReportPdfExport;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => ':memory:',
        'app.object_storage_method' => 'default',
        'filesystems.default' => 'local',
        'filesystems.storage_path_prefix' => 'reports-test',
    ]);

    foreach ([
        '2014_10_12_000000_create_users_table',
        '2023_10_04_135739_create_companies_table',
        '2023_10_05_061103_create_ticket_messages_table',
        '2024_01_16_084514_create_brands_table',
        '2025_06_25_000000_create_company_user_table',
        '2025_09_16_103342_create_ticket_stages_table',
    ] as $migration) {
        (require database_path("migrations/$migration.php"))->up();
    }

    Schema::create('tickets', function (Blueprint $table) {
        $table->id();
        foreach (['company_id', 'user_id', 'project_id', 'type_id', 'stage_id', 'master_id', 'parent_ticket_id', 'actual_processing_time'] as $name) {
            $table->unsignedBigInteger($name)->nullable();
        }
        $table->boolean('is_billable')->nullable();
        $table->boolean('is_billing_validated')->default(false);
        $table->string('parent_link_type')->nullable();
        $table->string('work_mode')->nullable();
        $table->string('description');
        $table->timestamps();
    });

    Schema::create('ticket_status_updates', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('ticket_id');
        $table->string('type');
        $table->string('content');
        $table->timestamps();
    });

    Schema::create('ticket_type_categories', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->boolean('is_request');
        $table->boolean('is_problem');
    });

    Schema::create('ticket_types', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        foreach (['company_id', 'brand_id', 'ticket_type_category_id'] as $name) {
            $table->unsignedBigInteger($name);
        }
        foreach (['is_project', 'is_scheduling', 'is_master'] as $name) {
            $table->boolean($name)->default(false);
        }
    });

    foreach ([
        '2025_05_08_095045_create_ticket_report_pdf_exports_table',
        '2025_11_05_084735_create_project_report_pdf_exports_table',
        '2026_12_30_120001_add_previews_to_pdf_report_exports',
    ] as $migration) {
        (require database_path("migrations/$migration.php"))->up();
    }

    Schema::table('ticket_report_pdf_exports', function (Blueprint $table) {
        $table->foreignId('user_id')->nullable()->constrained();
    });
    foreach (['ticket_report_pdf_exports', 'project_report_pdf_exports'] as $name) {
        Schema::table($name, function (Blueprint $table) {
            $table->timestamp('last_regenerated_at')->nullable();
        });
    }

    Schema::table('users', function (Blueprint $table) {
        $table->boolean('is_admin')->default(false);
        $table->boolean('is_company_admin')->default(false);
    });
    $this->admin = User::create(['name' => 'Admin', 'email' => 'pdf-admin@example.test', 'password' => 'password', 'is_admin' => true]);
    Sanctum::actingAs($this->admin);
    Bus::fake([GeneratePdfReport::class, GeneratePdfProjectReport::class]);
    Storage::fake('local');
});

it('generates a draft before billing validation and rechecks it for the linked final report', function (string $kind) {
    $company = DB::table('companies')->insertGetId(['name' => 'Test', 'sla' => 'test']);
    $brand = DB::table('brands')->insertGetId(['name' => 'Test']);
    $category = DB::table('ticket_type_categories')->insertGetId(['name' => 'Supporto', 'is_request' => true, 'is_problem' => false]);
    $type = ['name' => 'Supporto', 'company_id' => $company, 'brand_id' => $brand, 'ticket_type_category_id' => $category];
    $stage = DB::table('ticket_stages')->insertGetId(['name' => 'Chiuso', 'system_key' => 'closed']);
    $ticket = ['company_id' => $company, 'user_id' => $this->admin->id, 'stage_id' => $stage, 'created_at' => '2025-01-03 10:00:00'];

    $params = ['start_date' => '2025-01-01', 'end_date' => '2025-01-10', 'optional_parameters' => ['type' => 'request']];
    $project = null;
    if ($kind === 'project') {
        $project = DB::table('tickets')->insertGetId($ticket + [
            'type_id' => DB::table('ticket_types')->insertGetId($type + ['is_project' => true]),
            'description' => 'Progetto',
        ]);
        $params['project_id'] = $project;
    } else {
        $params['company_id'] = $company;
    }

    $ticketId = DB::table('tickets')->insertGetId($ticket + [
        'project_id' => $project,
        'type_id' => DB::table('ticket_types')->insertGetId($type),
        'description' => 'Ticket chiuso',
        'is_billable' => true,
        'actual_processing_time' => 30,
        'work_mode' => null,
    ]);
    DB::table('ticket_status_updates')->insert([
        'ticket_id' => $ticketId,
        'type' => 'closing',
        'content' => 'Chiuso',
        'created_at' => '2025-01-04 10:00:00',
    ]);

    [$model, $job, $view] = $kind === 'project'
        ? [ProjectReportPdfExport::class, GeneratePdfProjectReport::class, 'pdf.exportprojectpdf']
        : [TicketReportPdfExport::class, GeneratePdfReport::class, 'pdf.exportpdf'];
    $api = "/api/$kind-pdf-report";

    $previewId = $this->postJson("$api/export", $params + ['is_preview' => true])
        ->assertOk()->assertJsonPath('report.is_preview', true)->json('report.id');
    $this->postJson("$api/$previewId/finalize")->assertUnprocessable();
    $this->postJson("$api/regenerate", ['id' => $previewId])->assertConflict();
    $this->postJson("$api/update", ['id' => $previewId, 'is_approved_billing' => true])->assertUnprocessable();

    Pdf::shouldReceive('output')->times(3)->andReturn('%PDF-1.7');
    Pdf::shouldReceive('setOptions')->times(3);
    Pdf::shouldReceive('loadView')->twice()->with($view, Mockery::on(fn ($data) => $data['is_preview'] === true))->andReturnSelf();
    Pdf::shouldReceive('loadView')->once()->with($view, Mockery::on(fn ($data) => $data['is_preview'] === false))->andReturnSelf();
    $previewJob = Bus::dispatched($job)->sole();
    try {
        $previewJob->handle();
        $this->fail('The preview job should reject a ticket with no work mode.');
    } catch (Exception $error) {
        expect($error->getMessage())->toContain('non ha la modalità di lavoro');
        $previewJob->failed($error);
    }

    DB::table('tickets')->where('id', $ticketId)->update(['work_mode' => 'remote']);
    $this->postJson("$api/regenerate", ['id' => $previewId])->assertOk()
        ->assertJsonPath('report.id', $previewId)->assertJsonPath('report.is_preview', true);
    Bus::dispatched($job)->last()->handle();

    $preview = $model::findOrFail($previewId);
    expect((bool) $preview->is_generated)->toBeTrue();
    Storage::disk('local')->assertExists('reports-test/'.$preview->file_path);
    $this->getJson("$api/download/$previewId")->assertOk();
    $this->getJson("$api/preview/$previewId")->assertOk()->assertJsonPath('filename', $preview->file_name);

    $finalId = $this->postJson("$api/$previewId/finalize", ['end_date' => '2025-02-01'])
        ->assertAccepted()->assertJsonPath('report.preview_id', $previewId)->json('report.id');
    $this->postJson("$api/$previewId/finalize")->assertOk()->assertJsonPath('report.id', $finalId);
    $this->postJson("$api/regenerate", ['id' => $finalId])->assertConflict();
    Bus::assertDispatchedTimes($job, 3);
    $this->getJson("$api/list/".($project ?? $company))->assertOk()
        ->assertJsonFragment(['id' => $previewId, 'is_preview' => true, 'final_report_exists' => true]);

    $final = $model::findOrFail($finalId);
    expect($final->is_preview)->toBeFalse()
        ->and($final->only(['company_id', 'start_date', 'end_date', 'optional_parameters']))
        ->toEqual($preview->only(['company_id', 'start_date', 'end_date', 'optional_parameters']))
        ->and($final->file_path)->not->toBe($preview->file_path);

    $finalJob = Bus::dispatched($job)->last();
    try {
        $finalJob->handle();
        $this->fail('The final job should reject a ticket with billing validation pending.');
    } catch (Exception $error) {
        expect($error->getMessage())->toContain('non ha la validazione fatturabilità');
        $finalJob->failed($error);
    }
    Storage::disk('local')->assertMissing('reports-test/'.$final->file_path);

    $standaloneId = $this->postJson("$api/export", $params)->assertOk()->json('report.id');
    $this->postJson("$api/$standaloneId/generate-preview")->assertUnprocessable();
    $standaloneJob = Bus::dispatched($job)->last();
    try {
        $standaloneJob->handle();
        $this->fail('The standalone final job should reject a ticket with billing validation pending.');
    } catch (Exception $error) {
        expect($error->getMessage())->toContain('non ha la validazione fatturabilità');
        $standaloneJob->failed($error);
    }

    $fallbackPreviewId = $this->postJson("$api/$standaloneId/generate-preview", ['end_date' => '2025-02-01'])
        ->assertAccepted()->assertJsonPath('report.is_preview', true)->json('report.id');
    $this->postJson("$api/$standaloneId/generate-preview")->assertOk()
        ->assertJsonPath('report.id', $fallbackPreviewId);
    Bus::assertDispatchedTimes($job, 5);
    Bus::dispatched($job)->last()->handle();

    $standalone = $model::findOrFail($standaloneId);
    $fallbackPreview = $model::findOrFail($fallbackPreviewId);
    expect((bool) $standalone->is_failed)->toBeTrue()
        ->and($standalone->preview_id)->toBe($fallbackPreviewId)
        ->and($fallbackPreview->only(['company_id', 'project_id', 'start_date', 'end_date', 'optional_parameters']))
        ->toEqual($standalone->only(['company_id', 'project_id', 'start_date', 'end_date', 'optional_parameters']));
    Storage::disk('local')->assertExists('reports-test/'.$fallbackPreview->file_path);
    $this->postJson("$api/$fallbackPreviewId/finalize")->assertOk()->assertJsonPath('report.id', $standaloneId);

    DB::table('tickets')->where('id', $ticketId)->update(['is_billing_validated' => true]);
    $this->postJson("$api/regenerate", ['id' => $finalId])->assertOk();
    Bus::dispatched($job)->last()->handle();
    expect((bool) $final->fresh()->is_generated)->toBeTrue();
    Storage::disk('local')->assertExists(['reports-test/'.$preview->file_path, 'reports-test/'.$final->file_path]);

    $companyAdmin = User::create(['name' => 'Company Admin', 'email' => 'pdf-company@example.test', 'password' => 'password', 'is_company_admin' => true]);
    $companyAdmin->companies()->attach($company);
    Sanctum::actingAs($companyAdmin);
    $this->postJson("$api/export", $params + ['is_preview' => true])->assertForbidden();
    $this->postJson("$api/$previewId/finalize")->assertForbidden();
    $this->postJson("$api/$standaloneId/generate-preview")->assertForbidden();
    $this->postJson("$api/regenerate", ['id' => $previewId])->assertUnauthorized();
    $this->getJson("$api/preview/$previewId")->assertForbidden();
    $this->getJson("$api/download/$previewId")->assertForbidden();
})->with(['ticket', 'project']);
