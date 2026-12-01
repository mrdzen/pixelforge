<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('generations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('provider_id')->nullable()->unique();
            $table->string('status')->index();
            $table->text('prompt');
            $table->string('size');
            $table->string('quality');
            $table->json('reference_images');
            $table->unsignedSmallInteger('markup_bps');
            $table->unsignedBigInteger('estimated_charge_nano');
            $table->json('rates')->nullable();
            $table->unsignedInteger('input_text_tokens')->nullable();
            $table->unsignedInteger('input_image_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('reasoning_tokens')->nullable();
            $table->unsignedBigInteger('provider_cost_nano')->nullable();
            $table->unsignedBigInteger('charge_nano')->nullable();
            $table->text('image_url')->nullable();
            $table->timestamp('image_url_expires_at')->nullable();
            $table->string('failure_source')->nullable();
            $table->string('error_code')->nullable();
            $table->string('error_message')->nullable();
            $table->unsignedTinyInteger('submit_errors')->default(0);
            $table->boolean('create_outcome_unknown')->default(false)->index();
            $table->timestamp('confirming_since')->nullable();
            $table->timestamp('last_submit_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable()->index();
            $table->timestamps();

            $table->index(['user_id', 'id']);
            $table->index(['status', 'updated_at']);
        });

        // Postgres has no unsigned integers; SQLite cannot add a constraint to an existing table.
        if (DB::getDriverName() === 'pgsql') {
            foreach (['estimated_charge_nano', 'provider_cost_nano', 'charge_nano', 'input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'] as $column) {
                DB::statement("ALTER TABLE generations ADD CONSTRAINT generations_{$column}_non_negative CHECK ({$column} >= 0)");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('generations');
    }
};
