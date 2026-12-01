<?php

namespace App\Actions\Admin;

use App\Enums\GenerationStatus;
use App\Models\ProviderUsageDay;
use App\Models\User;
use App\Services\Pixelforge\Data\TokenUsage;
use App\Support\Money;
use App\Support\ReportFigures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Spend, provider cost, and profit per UTC day and user, plus a per-day comparison
 * with Pixelforge's own usage copy.
 *
 * Our figures come from `generations`, never from the ledger: a succeeded
 * generation belongs to the UTC day of its `completed_at` — the rule GET /v1/usage
 * uses — while its charge entry is dated when we learned of the success. Every
 * amount is exact (9 decimals). Reads the database only; never calls Pixelforge.
 *
 * @phpstan-type OurRow array{day: string, userId: int, figures: ReportFigures, tokens: int, lastCompletedAt: CarbonImmutable}
 * @phpstan-type OurDay array{figures: ReportFigures, tokens: int, lastCompletedAt: CarbonImmutable}
 */
class BuildAdminReport
{
    /**
     * @return array{days: list<array<string, mixed>>, total: array<string, mixed>, reconciliation: list<array<string, mixed>>, usageSyncedAt: string|null}
     */
    public function handle(CarbonImmutable $startDate, CarbonImmutable $endDate): array
    {
        $rows = $this->ourRows($startDate, $endDate);
        $users = User::query()->whereIn('id', $rows->pluck('userId')->unique())->get(['id', 'name', 'email'])->keyBy('id');

        $days = [];
        $ourDays = [];
        $grandTotal = ReportFigures::zero();

        foreach ($rows->groupBy('day')->sortKeysDesc() as $date => $dayRows) {
            $dayRows = $dayRows->sort(fn (array $a, array $b) => [$users[$a['userId']]->name, $a['userId']] <=> [$users[$b['userId']]->name, $b['userId']]);
            $dayTotal = $dayRows->reduce(fn (ReportFigures $sum, array $row) => $sum->plus($row['figures']), ReportFigures::zero());
            $grandTotal = $grandTotal->plus($dayTotal);

            $ourDays[(string) $date] = [
                'figures' => $dayTotal,
                'tokens' => $dayRows->sum(fn (array $row) => $row['tokens']),
                'lastCompletedAt' => $dayRows->max(fn (array $row) => $row['lastCompletedAt']),
            ];

            $days[] = [
                'date' => (string) $date,
                'rows' => $dayRows->map(fn (array $row) => [
                    'user' => $users[$row['userId']]->only(['id', 'name', 'email']),
                    ...$row['figures']->toArray(),
                ])->values()->all(),
                'total' => $dayTotal->toArray(),
            ];
        }

        return [
            'days' => $days,
            'total' => $grandTotal->toArray(),
            'reconciliation' => $this->reconciliation($ourDays, $startDate, $endDate),
            'usageSyncedAt' => $this->lastSync()?->toIso8601String(),
        ];
    }

    /**
     * One row per UTC day and user: succeeded generations completed in the range.
     *
     * @return Collection<int, OurRow>
     */
    private function ourRows(CarbonImmutable $startDate, CarbonImmutable $endDate): Collection
    {
        return DB::table('generations')
            ->where('status', GenerationStatus::Succeeded->value)
            ->where('completed_at', '>=', $startDate->startOfDay())
            ->where('completed_at', '<', $endDate->startOfDay()->addDay())
            ->selectRaw('DATE(completed_at) AS day, user_id, COUNT(*) AS generations')
            ->selectRaw('SUM(charge_nano) AS spend, SUM(provider_cost_nano) AS cost')
            ->selectRaw('SUM('.implode(' + ', TokenUsage::FIELDS).') AS tokens')
            ->selectRaw('MAX(completed_at) AS last_completed_at')
            ->groupByRaw('DATE(completed_at), user_id')
            ->get()
            ->map(fn (object $row): array => [
                'day' => (string) $row->day,
                'userId' => (int) $row->user_id,
                'figures' => new ReportFigures((int) $row->generations, Money::fromDatabaseSum($row->spend), Money::fromDatabaseSum($row->cost)),
                'tokens' => (int) $row->tokens,
                'lastCompletedAt' => CarbonImmutable::parse($row->last_completed_at),
            ]);
    }

    /**
     * Days on which either side recorded activity, newest first. A day with
     * nothing on our side and nothing (or no row) on Pixelforge's is left out.
     *
     * @param  array<string, OurDay>  $ourDays
     * @return list<array<string, mixed>>
     */
    private function reconciliation(array $ourDays, CarbonImmutable $startDate, CarbonImmutable $endDate): array
    {
        $provider = ProviderUsageDay::query()
            ->whereBetween('date', [$startDate->toDateString(), $endDate->toDateString()])
            ->get()
            ->keyBy('date');

        $dates = collect(array_keys($ourDays))
            ->merge($provider->filter(fn (ProviderUsageDay $day) => $day->hasActivity())->keys())
            ->unique()
            ->sortDesc();

        $days = [];

        foreach ($dates as $date) {
            $ours = $ourDays[$date] ?? null;
            $oursCost = $ours['figures']->providerCost ?? Money::zero();
            $theirs = $provider->get($date);

            $days[] = [
                'date' => $date,
                'ours' => $oursCost->toExactAmount(),
                'pixelforge' => $theirs?->cost()->toExactAmount(),
                'oursGenerations' => $ours['figures']->generations ?? 0,
                'pixelforgeGenerations' => $theirs?->generations,
                'oursTokens' => $ours['tokens'] ?? 0,
                'pixelforgeTokens' => $theirs?->totalTokens(),
                'status' => $this->status($oursCost, $ours['lastCompletedAt'] ?? null, $theirs),
            ];
        }

        return $days;
    }

    private function status(Money $ours, ?CarbonImmutable $lastCompletedAt, ?ProviderUsageDay $theirs): string
    {
        if ($theirs === null) {
            return 'not_synced';
        }

        if ($ours->equals($theirs->cost())) {
            return 'match';
        }

        // Our records for the day are as new as the provider copy or newer (both are kept
        // in whole seconds): wait for the next sync.
        return $lastCompletedAt?->greaterThanOrEqualTo($theirs->synced_at) === true ? 'awaiting_sync' : 'mismatch';
    }

    /** The latest sync of any day, not only of the range: "Pixelforge data as of". */
    private function lastSync(): ?CarbonImmutable
    {
        $syncedAt = ProviderUsageDay::query()->max('synced_at');

        return $syncedAt === null ? null : CarbonImmutable::parse($syncedAt);
    }
}
