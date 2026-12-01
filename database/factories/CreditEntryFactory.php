<?php

namespace Database\Factories;

use App\Enums\CreditEntryType;
use App\Models\CreditEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CreditEntry>
 */
class CreditEntryFactory extends Factory
{
    /**
     * A $5.00 credit purchase.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'type' => CreditEntryType::Purchase,
            'amount_nano' => 5_000_000_000,
            'idempotency_key' => (string) Str::uuid(),
        ];
    }
}
