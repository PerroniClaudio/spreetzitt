<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_imports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('actor_id');
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->timestamps();
        });

        Schema::create('email_deliveries', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 48);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedBigInteger('ticket_id')->nullable()->index();
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->boolean('company_visible')->default(false);
            $table->uuid('import_id')->nullable()->index();
            $table->string('batch_key', 48)->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->unsignedBigInteger('activation_token_id')->nullable();
            $table->string('recipient', 254);
            $table->string('deduplication_key', 64)->nullable()->unique();
            $table->longText('payload')->nullable();
            $table->string('status', 24);
            $table->unsignedTinyInteger('priority')->default(10);
            $table->unsignedTinyInteger('automatic_attempts')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->uuid('current_attempt_id')->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->timestamps();
            $table->index(['status', 'available_at']);
            $table->index(['kind', 'source_id']);
        });

        Schema::create('email_delivery_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('email_delivery_id')->constrained()->cascadeOnDelete();
            $table->string('recipient', 254);
            $table->string('provider', 48);
            $table->string('status', 24);
            $table->string('message_id')->nullable();
            $table->string('provider_message_id')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamp('provider_event_at')->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_delivery_attempts');
        Schema::dropIfExists('email_deliveries');
        Schema::dropIfExists('user_imports');
    }
};
