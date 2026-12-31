<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['ticket_report_pdf_exports', 'project_report_pdf_exports'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->boolean('is_preview')->default(false);
                $table->foreignId('preview_id')->nullable()->unique()->constrained($name)->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['ticket_report_pdf_exports', 'project_report_pdf_exports'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['preview_id']);
                $table->dropUnique(['preview_id']);
                $table->dropColumn(['is_preview', 'preview_id']);
            });
        }
    }
};
