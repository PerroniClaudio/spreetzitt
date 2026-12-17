<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        // Conserva tutti gli ID, anche quelli disabilitati e già associati ai ticket.
        $duplicates = DB::table('billable_value_causes')
            ->select('name')
            ->groupBy('name')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('name');

        foreach ($duplicates as $name) {
            $causes = DB::table('billable_value_causes')->where('name', $name)
                ->orderByRaw('CASE WHEN deleted_at IS NULL THEN 0 ELSE 1 END')
                ->orderBy('id')->get();

            foreach ($causes->skip(1) as $cause) {
                $suffix = ' (ID '.$cause->id.')';
                $base = Str::limit($cause->name, 255 - mb_strlen($suffix), '');
                $candidate = $base.$suffix;
                $attempt = 1;
                while (DB::table('billable_value_causes')->where('name', $candidate)->exists()) {
                    $suffix = ' (ID '.$cause->id.'-'.$attempt++.')';
                    $candidate = Str::limit($cause->name, 255 - mb_strlen($suffix), '').$suffix;
                }
                DB::table('billable_value_causes')->where('id', $cause->id)->update(['name' => $candidate]);
            }
        }

        Schema::table('billable_value_causes', function (Blueprint $table) {
            $table->unique('name');
        });
    }

    public function down(): void
    {
        Schema::table('billable_value_causes', function (Blueprint $table) {
            $table->dropUnique(['name']);
        });
    }
};
