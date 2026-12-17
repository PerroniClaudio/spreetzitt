<?php

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class);

it('preserves duplicate cause ids and ticket associations while enforcing unique names', function () {
    $previous = config('database.default');
    config(['database.connections.cause_migration_test' => [
        'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
    ], 'database.default' => 'cause_migration_test']);

    try {
        DB::statement('CREATE TABLE billable_value_causes (id INTEGER PRIMARY KEY, name VARCHAR(255) COLLATE NOCASE NOT NULL, deleted_at DATETIME NULL)');
        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('billable_value_cause_id')->constrained('billable_value_causes');
        });
        DB::table('billable_value_causes')->insert([
            ['id' => 1, 'name' => 'Causa', 'deleted_at' => '2025-01-01 00:00:00'],
            ['id' => 2, 'name' => 'causa', 'deleted_at' => null],
            ['id' => 3, 'name' => 'Causa (ID 1)', 'deleted_at' => null],
        ]);
        DB::table('tickets')->insert(['id' => 1, 'billable_value_cause_id' => 1]);

        $migration = require database_path('migrations/2026_12_17_000001_unique_billable_value_cause_names.php');
        $migration->up();

        expect(DB::table('billable_value_causes')->count())->toBe(3)
            ->and(DB::table('billable_value_causes')->where('id', 2)->value('name'))->toBe('causa')
            ->and(DB::table('billable_value_causes')->where('id', 1)->value('name'))->toBe('Causa (ID 1-1)')
            ->and(DB::table('tickets')->where('id', 1)->value('billable_value_cause_id'))->toBe(1);
        expect(fn () => DB::table('billable_value_causes')->insert(['name' => 'CAUSA']))->toThrow(QueryException::class);
        $migration->down();
        DB::table('billable_value_causes')->insert(['name' => 'CAUSA']);
    } finally {
        DB::purge('cause_migration_test');
        config(['database.default' => $previous]);
    }
});
