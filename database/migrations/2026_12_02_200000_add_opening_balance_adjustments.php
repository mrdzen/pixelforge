<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Users who generated before balances existed have a negative ledger sum (charges
 * only). One adjustment per such user brings the balance to zero, so nobody starts
 * the credit system in debt.
 */
return new class extends Migration
{
    public function up(): void
    {
        $negative = DB::table('credit_entries')
            ->selectRaw('user_id, SUM(amount_nano) AS balance')
            ->groupBy('user_id')
            ->havingRaw('SUM(amount_nano) < 0')
            ->orderBy('user_id')
            ->get();

        $now = now();

        foreach ($negative as $row) {
            DB::table('credit_entries')->insert([
                'user_id' => $row->user_id,
                'type' => 'adjustment',
                'amount_nano' => -(int) $row->balance,
                'note' => 'opening balance before credits',
                'created_at' => $now,
            ]);
        }
    }

    /** Ledger rows are never deleted; a leftover adjustment is harmless without balances. */
    public function down(): void {}
};
