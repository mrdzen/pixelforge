<?php

namespace App\Models;

use App\Enums\CreditEntryType;
use Carbon\CarbonImmutable;
use Database\Factories\CreditEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One row of the append-only credit ledger. A user's balance is the sum of their entries.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $generation_id
 * @property CreditEntryType $type
 * @property int $amount_nano
 * @property string|null $idempotency_key
 * @property string|null $note
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['user_id', 'generation_id', 'type', 'amount_nano', 'idempotency_key', 'note'])]
class CreditEntry extends Model
{
    /** @use HasFactory<CreditEntryFactory> */
    use HasFactory;

    public const null UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'type' => CreditEntryType::class,
            'amount_nano' => 'integer',
        ];
    }

    /**
     * The ledger's invariants, enforced here as well as by database constraints,
     * so a bad write fails with a clear message before it reaches the database.
     * These hooks only refuse writes; they never change data.
     */
    protected static function booted(): void
    {
        static::creating(function (CreditEntry $entry): void {
            if (! $entry->type->allowsAmount($entry->amount_nano)) {
                throw new LogicException("A {$entry->type->value} entry cannot have the amount {$entry->amount_nano}.");
            }

            if ($entry->type === CreditEntryType::Adjustment && blank($entry->note)) {
                throw new LogicException('An adjustment entry needs a note.');
            }
        });

        static::updating(fn () => throw new LogicException('Credit entries are append-only and cannot be updated.'));
        static::deleting(fn () => throw new LogicException('Credit entries are append-only and cannot be deleted.'));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Generation, $this> */
    public function generation(): BelongsTo
    {
        return $this->belongsTo(Generation::class);
    }
}
