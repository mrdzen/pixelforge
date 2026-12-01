<?php

namespace Tests\Feature\Admin;

use App\Enums\CreditEntryType;
use App\Models\CreditEntry;
use App\Models\Generation;
use App\Models\ProviderUsageDay;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00'));
    $this->admin = User::factory()->admin()->create(['name' => 'Ada Admin']);
});

/** @param  callable(Assert): mixed  $assert */
function reportPage(User $user, callable $assert, array $query = []): void
{
    test()->actingAs($user)
        ->get(route('admin.report.index', $query))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $assert($page->component('admin/report/Index')));
}

/** A succeeded generation with the given money, completed at a UTC moment. */
function completedGeneration(User $user, string $completedAt, int $charge, int $cost, int $tokens = 1749): Generation
{
    return Generation::factory()->for($user)->succeeded()->create([
        'completed_at' => CarbonImmutable::parse($completedAt),
        'charge_nano' => $charge,
        'provider_cost_nano' => $cost,
        'input_text_tokens' => 0,
        'input_image_tokens' => 0,
        'output_tokens' => $tokens,
        'reasoning_tokens' => 0,
    ]);
}

function providerDay(string $date, int $cost, string $syncedAt = '2026-12-02 11:50:00', int $generations = 1, int $tokens = 1749): void
{
    ProviderUsageDay::query()->insert([
        'date' => $date,
        'generations' => $generations,
        'input_text_tokens' => 0,
        'input_image_tokens' => 0,
        'output_tokens' => $tokens,
        'reasoning_tokens' => 0,
        'cost_nano' => $cost,
        'synced_at' => CarbonImmutable::parse($syncedAt),
    ]);
}

/** @return array{formatted: string, exact: string} */
function exactAmount(string $usd): array
{
    return ['formatted' => '$'.$usd, 'exact' => $usd];
}

it('redirects guests to login', function () {
    $this->get(route('admin.report.index'))->assertRedirect(route('login'));
});

it('forbids users who are not admins', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('admin.report.index'))
        ->assertForbidden();
});

it('defaults to the last 30 UTC days, ending today', function () {
    reportPage($this->admin, fn (Assert $page) => $page
        ->where('filters', ['startDate' => '2026-11-03', 'endDate' => '2026-12-02'])
        ->where('days', [])
        ->where('reconciliation', [])
        ->where('usageSyncedAt', null)
        ->where('total', [
            'generations' => 0,
            'spend' => exactAmount('0.000000000'),
            'providerCost' => exactAmount('0.000000000'),
            'profit' => exactAmount('0.000000000'),
        ]));
});

it('reports spend, cost, and profit per UTC day and user with exact totals (AC-13)', function () {
    $bob = User::factory()->create(['name' => 'Bob']);

    completedGeneration($this->admin, '2026-12-01 09:00:00', 65_056_250, 52_045_000);
    completedGeneration($this->admin, '2026-12-01 10:00:00', 1_250, 1_000);
    completedGeneration($bob, '2026-12-01 11:00:00', 125, 100);
    completedGeneration($bob, '2026-11-30 08:00:00', 25, 20);

    // Not counted: unfinished, failed, or completed outside the range.
    Generation::factory()->for($bob)->processing()->create();
    Generation::factory()->for($bob)->failedByApp()->create();
    completedGeneration($bob, '2026-11-02 23:59:59', 999, 1);

    reportPage($this->admin, fn (Assert $page) => $page
        ->has('days', 2)
        ->where('days.0.date', '2026-12-01')
        ->where('days.0.rows', [
            [
                'user' => ['id' => $this->admin->id, 'name' => 'Ada Admin', 'email' => $this->admin->email],
                'generations' => 2,
                'spend' => exactAmount('0.065057500'),
                'providerCost' => exactAmount('0.052046000'),
                'profit' => exactAmount('0.013011500'),
            ],
            [
                'user' => ['id' => $bob->id, 'name' => 'Bob', 'email' => $bob->email],
                'generations' => 1,
                'spend' => exactAmount('0.000000125'),
                'providerCost' => exactAmount('0.000000100'),
                'profit' => exactAmount('0.000000025'),
            ],
        ])
        ->where('days.0.total', [
            'generations' => 3,
            'spend' => exactAmount('0.065057625'),
            'providerCost' => exactAmount('0.052046100'),
            'profit' => exactAmount('0.013011525'),
        ])
        ->where('days.1.date', '2026-11-30')
        ->where('days.1.total.generations', 1)
        ->where('total', [
            'generations' => 4,
            'spend' => exactAmount('0.065057650'),
            'providerCost' => exactAmount('0.052046120'),
            'profit' => exactAmount('0.013011530'),
        ]));
});

it('counts a generation on the UTC day it completed, even when its charge entry was written after midnight (AC-13)', function () {
    $generation = completedGeneration($this->admin, '2026-12-01 23:59:00', 1_250, 1_000);

    $this->travelTo(CarbonImmutable::parse('2026-12-02 00:00:30'));
    CreditEntry::factory()->create([
        'user_id' => $this->admin->id, 'generation_id' => $generation->id,
        'type' => CreditEntryType::Charge, 'amount_nano' => -1_250, 'idempotency_key' => null,
    ]);

    reportPage($this->admin, fn (Assert $page) => $page
        ->has('days', 1)
        ->where('days.0.date', '2026-12-01')
        ->where('days.0.total.spend', exactAmount('0.000001250')));
});

it('honours an explicit inclusive date range', function () {
    completedGeneration($this->admin, '2026-11-10 00:00:00', 125, 100);
    completedGeneration($this->admin, '2026-11-11 23:59:59', 125, 100);
    completedGeneration($this->admin, '2026-11-12 00:00:00', 125, 100);
    completedGeneration($this->admin, '2026-11-09 23:59:59', 125, 100);

    reportPage($this->admin, fn (Assert $page) => $page
        ->where('filters', ['startDate' => '2026-11-10', 'endDate' => '2026-11-11'])
        ->where('total.generations', 2)
        ->where('days.0.date', '2026-11-11')
        ->where('days.1.date', '2026-11-10'),
        ['start_date' => '2026-11-10', 'end_date' => '2026-11-11']);
});

it('compares each day with Pixelforge usage: match, mismatch, awaiting sync, not synced (AC-14)', function () {
    // Match: equal costs.
    completedGeneration($this->admin, '2026-11-27 10:00:00', 1_250, 1_000);
    providerDay('2026-11-27', 1_000, '2026-11-28 00:10:00');

    // Mismatch: Pixelforge billed more, and its copy is newer than our records.
    completedGeneration($this->admin, '2026-11-28 10:00:00', 1_250, 1_000);
    providerDay('2026-11-28', 1_500, '2026-11-29 00:10:00', generations: 2, tokens: 3000);

    // Awaiting sync: our generation completed after the provider copy was taken.
    completedGeneration($this->admin, '2026-12-02 11:55:00', 1_250, 1_000);
    providerDay('2026-12-02', 0, '2026-12-02 11:50:00', generations: 0, tokens: 0);

    // Not synced: no provider row for the day.
    completedGeneration($this->admin, '2026-11-29 10:00:00', 1_250, 1_000);

    // Only Pixelforge has activity: shown as a mismatch, never hidden.
    providerDay('2026-11-26', 2_000, '2026-11-27 00:10:00');

    // No activity on either side: left out.
    providerDay('2026-11-25', 0, '2026-11-26 00:10:00', generations: 0, tokens: 0);

    reportPage($this->admin, fn (Assert $page) => $page
        ->where('usageSyncedAt', '2026-12-02T11:50:00+00:00')
        ->has('reconciliation', 5)
        ->where('reconciliation.0', [
            'date' => '2026-12-02', 'ours' => exactAmount('0.000001000'), 'pixelforge' => exactAmount('0.000000000'),
            'oursGenerations' => 1, 'pixelforgeGenerations' => 0, 'oursTokens' => 1749, 'pixelforgeTokens' => 0,
            'status' => 'awaiting_sync',
        ])
        ->where('reconciliation.1', [
            'date' => '2026-11-29', 'ours' => exactAmount('0.000001000'), 'pixelforge' => null,
            'oursGenerations' => 1, 'pixelforgeGenerations' => null, 'oursTokens' => 1749, 'pixelforgeTokens' => null,
            'status' => 'not_synced',
        ])
        ->where('reconciliation.2', [
            'date' => '2026-11-28', 'ours' => exactAmount('0.000001000'), 'pixelforge' => exactAmount('0.000001500'),
            'oursGenerations' => 1, 'pixelforgeGenerations' => 2, 'oursTokens' => 1749, 'pixelforgeTokens' => 3000,
            'status' => 'mismatch',
        ])
        ->where('reconciliation.3.date', '2026-11-27')
        ->where('reconciliation.3.status', 'match')
        ->where('reconciliation.4', [
            'date' => '2026-11-26', 'ours' => exactAmount('0.000000000'), 'pixelforge' => exactAmount('0.000002000'),
            'oursGenerations' => 0, 'pixelforgeGenerations' => 1, 'oursTokens' => 0, 'pixelforgeTokens' => 1749,
            'status' => 'mismatch',
        ]));
});

it('rejects an invalid date range', function (array $query, string $field) {
    $this->actingAs($this->admin)
        ->get(route('admin.report.index', $query))
        ->assertSessionHasErrors($field);
})->with([
    'not a date' => [['start_date' => 'yesterday'], 'start_date'],
    'impossible date' => [['end_date' => '2026-02-30'], 'end_date'],
    'end before start' => [['start_date' => '2026-11-10', 'end_date' => '2026-11-09'], 'end_date'],
    'more than 92 days' => [['start_date' => '2026-08-01', 'end_date' => '2026-11-01'], 'end_date'],
    'start after the default end' => [['start_date' => '2026-12-03'], 'start_date'],
    'start only, more than 92 days back' => [['start_date' => '2026-08-01'], 'start_date'],
]);

it('sends a rejected range back to the report the admin came from', function () {
    $from = route('admin.report.index', ['start_date' => '2026-11-01', 'end_date' => '2026-11-05']);

    $this->actingAs($this->admin)
        ->from($from)
        ->get(route('admin.report.index', ['start_date' => '2026-11-10', 'end_date' => '2026-11-09']))
        ->assertRedirect($from);
});

it('sends a rejected range typed into the address bar to the default report, not elsewhere', function () {
    $this->actingAs($this->admin)
        ->from(route('generations.index'))
        ->get(route('admin.report.index', ['start_date' => 'yesterday']))
        ->assertRedirect(route('admin.report.index'));
});

it('falls back to the default range for empty dates', function () {
    reportPage($this->admin, fn (Assert $page) => $page
        ->where('filters', ['startDate' => '2026-11-03', 'endDate' => '2026-12-02']),
        ['start_date' => '', 'end_date' => '']);
});

it('lists users with the same name in a stable order', function () {
    $first = User::factory()->create(['name' => 'Sam']);
    $second = User::factory()->create(['name' => 'Sam']);
    completedGeneration($second, '2026-12-01 10:00:00', 125, 100);
    completedGeneration($first, '2026-12-01 11:00:00', 125, 100);

    reportPage($this->admin, fn (Assert $page) => $page
        ->where('days.0.rows.0.user.id', $first->id)
        ->where('days.0.rows.1.user.id', $second->id));
});

it('calls a day awaiting sync when our last completion is in the same second as the sync', function () {
    completedGeneration($this->admin, '2026-12-02 11:50:00', 1_250, 1_000);
    providerDay('2026-12-02', 0, '2026-12-02 11:50:00', generations: 0, tokens: 0);

    reportPage($this->admin, fn (Assert $page) => $page->where('reconciliation.0.status', 'awaiting_sync'));
});

it('accepts a range of exactly 92 days', function () {
    reportPage($this->admin, fn (Assert $page) => $page
        ->where('filters', ['startDate' => '2026-08-02', 'endDate' => '2026-11-01']),
        ['start_date' => '2026-08-02', 'end_date' => '2026-11-01']);
});

it('runs a fixed number of queries however many days and users it reports', function () {
    $countQueries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->admin)->get(route('admin.report.index'))->assertOk();

        return count(DB::getQueryLog());
    };

    completedGeneration($this->admin, '2026-12-01 10:00:00', 125, 100);
    $one = $countQueries();

    foreach (range(1, 4) as $day) {
        completedGeneration(User::factory()->create(), "2026-11-2{$day} 10:00:00", 125, 100);
    }

    expect($countQueries())->toBe($one);
});
