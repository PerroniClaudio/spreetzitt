<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE tickets
                ADD COLUMN parent_link_type VARCHAR(16) NULL,
                DROP FOREIGN KEY tickets_parent_ticket_id_foreign,
                ADD CONSTRAINT tickets_parent_ticket_keep_children_fk
                    FOREIGN KEY (parent_ticket_id) REFERENCES tickets (id) ON DELETE SET NULL');

            return;
        }

        Schema::table('tickets', function (Blueprint $table) {
            $table->string('parent_link_type', 16)->nullable();
            $table->dropForeign(['parent_ticket_id']);
            $table->foreign('parent_ticket_id', 'tickets_parent_ticket_keep_children_fk')
                ->references('id')->on('tickets')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('tickets')->whereNotNull('parent_link_type')->exists()) {
            throw new RuntimeException('Disabilitare le nuove azioni mantenendo la migrazione e i tipi di collegamento.');
        }

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE tickets
                DROP COLUMN parent_link_type,
                DROP FOREIGN KEY tickets_parent_ticket_keep_children_fk,
                ADD CONSTRAINT tickets_parent_ticket_id_foreign
                    FOREIGN KEY (parent_ticket_id) REFERENCES tickets (id) ON DELETE CASCADE');

            return;
        }

        Schema::table('tickets', function (Blueprint $table) {
            $table->dropColumn('parent_link_type');
            $table->dropForeign('tickets_parent_ticket_keep_children_fk');
            $table->foreign('parent_ticket_id')->references('id')->on('tickets')->cascadeOnDelete();
        });
    }
};
