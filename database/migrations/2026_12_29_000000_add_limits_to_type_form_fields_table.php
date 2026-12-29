<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('type_form_fields', function (Blueprint $table) {
            $table->json('limits')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('type_form_fields', function (Blueprint $table) {
            $table->dropColumn('limits');
        });
    }
};
