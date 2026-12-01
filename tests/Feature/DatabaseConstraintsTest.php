<?php

use App\Models\Generation;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| These tests bypass the models with raw inserts so only the database's CHECK
| constraints decide.
*/

it('refuses a credit entry whose sign does not match its type', function (string $type, int $amount) {
    $user = User::factory()->create();

    DB::table('credit_entries')->insert(['user_id' => $user->id, 'type' => $type, 'amount_nano' => $amount, 'created_at' => now()]);
})->with([
    'negative purchase' => ['purchase', -1],
    'positive hold' => ['hold', 1],
    'negative release' => ['release', -1],
    'positive charge' => ['charge', 1],
    'zero adjustment' => ['adjustment', 0],
    'unknown type' => ['bonus', 1],
])->throws(QueryException::class, 'credit_entries_amount_sign');

it('accepts a credit entry with the right sign', function () {
    $user = User::factory()->create();

    DB::table('credit_entries')->insert(['user_id' => $user->id, 'type' => 'hold', 'amount_nano' => -1, 'created_at' => now()]);

    expect(DB::table('credit_entries')->count())->toBe(1);
});

it('refuses a negative money or token amount on a generation', function (string $column) {
    $generation = Generation::factory()->create();

    DB::table('generations')->where('id', $generation->id)->update([$column => -1]);
})->with([
    'estimated_charge_nano', 'provider_cost_nano', 'charge_nano',
    'input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens',
])->throws(QueryException::class, 'non_negative');
