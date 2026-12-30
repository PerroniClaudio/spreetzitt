<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_delivery_attempts', function (Blueprint $table) {
            $table->index('message_id');
        });

        Schema::create('exchange_bounce_inboxes', function (Blueprint $table) {
            $table->string('inbox_key', 64)->primary();
            $table->text('cursor');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_bounce_inboxes');

        Schema::table('email_delivery_attempts', function (Blueprint $table) {
            $table->dropIndex(['message_id']);
        });
    }
};
