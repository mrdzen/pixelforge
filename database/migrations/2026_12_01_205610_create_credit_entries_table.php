<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only ledger: rows are never updated or deleted (enforced by the model).
        Schema::create('credit_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('generation_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('type');
            $table->bigInteger('amount_nano');
            $table->uuid('idempotency_key')->nullable()->unique();
            $table->string('note')->nullable();
            $table->timestamp('created_at')->nullable();

            // At most one hold, one release, and one charge per generation.
            $table->unique(['generation_id', 'type']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                ALTER TABLE credit_entries ADD CONSTRAINT credit_entries_amount_sign CHECK (
                    (type IN ('purchase', 'release') AND amount_nano > 0)
                    OR (type IN ('hold', 'charge') AND amount_nano < 0)
                    OR (type = 'adjustment' AND amount_nano <> 0)
                )
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_entries');
    }
};
