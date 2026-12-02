<?php

namespace App\Console\Commands;

use App\Enums\CreditEntryType;
use App\Enums\GenerationStatus;
use App\Support\Money;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only check that the ledger agrees with the generations it bills:
 *  1. per user and overall, the charge entries sum to minus the generations' charges;
 *  2. every succeeded generation with a charge has exactly one charge entry of minus
 *     that charge, and no other generation has a charge entry;
 *  3. every final generation with a hold has a release of exactly minus the hold,
 *     and no release exists without a hold.
 * Exits non-zero and lists every offending row otherwise.
 */
#[Signature('app:audit-ledger')]
#[Description('Check that charge entries match the charges recorded on generations and every final hold is released (read-only)')]
class AuditLedger extends Command
{
    public function handle(): int
    {
        $problems = [...$this->sumsPerUser(), ...$this->chargesPerGeneration(), ...$this->holdsReleased()];

        if ($problems === []) {
            $this->info('Ledger is consistent.');

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        return self::FAILURE;
    }

    /** @return list<string> */
    private function sumsPerUser(): array
    {
        $charged = DB::table('generations')
            ->selectRaw('user_id, SUM(charge_nano) AS total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id');

        $ledger = DB::table('credit_entries')
            ->where('type', CreditEntryType::Charge->value)
            ->selectRaw('user_id, SUM(amount_nano) AS total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id');

        $problems = [];
        $overallCharged = Money::zero();
        $overallLedger = Money::zero();

        foreach ($charged->keys()->merge($ledger->keys())->unique() as $userId) {
            $expected = Money::fromDatabaseSum($charged[$userId] ?? null);
            $actual = Money::fromDatabaseSum($ledger[$userId] ?? null);
            $overallCharged = $overallCharged->plus($expected);
            $overallLedger = $overallLedger->plus($actual);

            if (! $actual->equals($expected->negate())) {
                $problems[] = "User {$userId}: charge entries sum to {$actual->exact()}, generations charged {$expected->exact()}.";
            }
        }

        if (! $overallLedger->equals($overallCharged->negate())) {
            $problems[] = "Overall: charge entries sum to {$overallLedger->exact()}, generations charged {$overallCharged->exact()}.";
        }

        return $problems;
    }

    /** @return list<string> */
    private function chargesPerGeneration(): array
    {
        $billable = "generations.status = '".GenerationStatus::Succeeded->value."' AND generations.charge_nano > 0";

        $rows = DB::table('generations')
            ->leftJoin('credit_entries', function ($join): void {
                $join->on('credit_entries.generation_id', '=', 'generations.id')
                    ->where('credit_entries.type', CreditEntryType::Charge->value);
            })
            ->where(fn ($query) => $query->whereRaw($billable)->orWhereNotNull('credit_entries.id'))
            ->groupBy('generations.id', 'generations.status', 'generations.charge_nano')
            ->selectRaw("generations.id, generations.status, generations.charge_nano, ({$billable}) AS billable, COUNT(credit_entries.id) AS entries, SUM(credit_entries.amount_nano) AS amount")
            ->orderBy('generations.id')
            ->get();

        $problems = [];

        foreach ($rows as $row) {
            $entries = (int) $row->entries;
            $amount = Money::fromDatabaseSum($row->amount);
            $expected = Money::ofNano((int) $row->charge_nano)->negate();

            if (! (bool) $row->billable) {
                $problems[] = "Generation {$row->id} ({$row->status}, charged ".(int) $row->charge_nano.') has a charge entry.';
            } elseif ($entries !== 1) {
                $problems[] = "Generation {$row->id} has {$entries} charge entries; expected 1.";
            } elseif (! $amount->equals($expected)) {
                $problems[] = "Generation {$row->id}: charge entry {$amount->exact()} does not match its charge {$expected->exact()}.";
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private function holdsReleased(): array
    {
        $rows = DB::table('credit_entries')
            ->join('generations', 'generations.id', '=', 'credit_entries.generation_id')
            ->whereIn('credit_entries.type', [CreditEntryType::Hold->value, CreditEntryType::Release->value])
            ->groupBy('generations.id', 'generations.status')
            ->selectRaw('generations.id, generations.status')
            ->selectRaw('SUM(CASE WHEN credit_entries.type = ? THEN credit_entries.amount_nano END) AS hold', [CreditEntryType::Hold->value])
            ->selectRaw('SUM(CASE WHEN credit_entries.type = ? THEN credit_entries.amount_nano END) AS released', [CreditEntryType::Release->value])
            ->orderBy('generations.id')
            ->get();

        $problems = [];

        foreach ($rows as $row) {
            // A missing entry sums to SQL NULL, which fromDatabaseSum() would read as zero.
            $hold = $row->hold === null ? null : Money::fromDatabaseSum($row->hold);
            $released = $row->released === null ? null : Money::fromDatabaseSum($row->released);

            if ($hold === null) {
                $problems[] = "Generation {$row->id} has a release entry but no hold.";
            } elseif ($released === null) {
                if (GenerationStatus::from($row->status)->isFinal()) {
                    $problems[] = "Generation {$row->id} ({$row->status}) still has its hold of {$hold->exact()}.";
                }
            } elseif (! $released->equals($hold->negate())) {
                $problems[] = "Generation {$row->id}: release {$released->exact()} does not cancel its hold {$hold->exact()}.";
            }
        }

        return $problems;
    }
}
