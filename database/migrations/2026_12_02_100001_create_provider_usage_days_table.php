<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A local copy of GET /v1/usage, one row per UTC day, upserted by
        // pixelforge:sync-usage. Read by the admin report; never an input to billing.
        Schema::create('provider_usage_days', function (Blueprint $table) {
            $table->date('date')->primary();
            $table->unsignedInteger('generations');
            $table->unsignedBigInteger('input_text_tokens');
            $table->unsignedBigInteger('input_image_tokens');
            $table->unsignedBigInteger('output_tokens');
            $table->unsignedBigInteger('reasoning_tokens');
            $table->unsignedBigInteger('cost_nano');
            $table->timestamp('synced_at');
        });

        // Postgres has no unsigned integers.
        foreach (['generations', 'input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens', 'cost_nano'] as $column) {
            DB::statement("ALTER TABLE provider_usage_days ADD CONSTRAINT provider_usage_days_{$column}_non_negative CHECK ({$column} >= 0)");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_usage_days');
    }
};
