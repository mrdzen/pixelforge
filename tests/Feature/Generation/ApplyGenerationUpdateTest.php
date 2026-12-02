<?php

namespace Tests\Feature\Generation;

use App\Actions\Generation\ApplyGenerationUpdate;
use App\Enums\CreditEntryType;
use App\Enums\FailureSource;
use App\Enums\GenerationStatus;
use App\Models\CreditEntry;
use App\Models\Generation;
use App\Services\Pixelforge\Data\ProviderGeneration;
use App\Services\Pixelforge\Exceptions\InvalidProviderData;
use Illuminate\Support\Facades\Log;

function applyObject(Generation $generation, string $status, array $overrides = []): Generation
{
    app(ApplyGenerationUpdate::class)->handle($generation, ProviderGeneration::fromArray(providerObject($generation, $status, $overrides)));

    return $generation->refresh();
}

function expectSucceededAndCharged(Generation $generation): void
{
    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->provider_id)->toBe('gen_01JD8X4Q2W')
        ->and([$generation->input_text_tokens, $generation->input_image_tokens, $generation->output_tokens, $generation->reasoning_tokens])->toBe([9, 0, 1100, 640])
        ->and($generation->provider_cost_nano)->toBe(EXAMPLE_PROVIDER_COST)
        ->and($generation->charge_nano)->toBe(EXAMPLE_CHARGE)
        ->and($generation->failure_source)->toBeNull()
        ->and($generation->error_message)->toBeNull()
        ->and($generation->image_url)->toStartWith('https://pixelforge.promptedit.dev/images/')
        ->and($generation->image_url_expires_at?->toIso8601String())->toBe('2026-12-02T12:00:30+00:00')
        ->and($generation->completed_at?->toIso8601String())->toBe('2026-12-01T12:00:30+00:00');

    $charges = CreditEntry::query()->where('generation_id', $generation->id)->get();
    expect($charges)->toHaveCount(1)
        ->and($charges[0]->type)->toBe(CreditEntryType::Charge)
        ->and($charges[0]->amount_nano)->toBe(-EXAMPLE_CHARGE)
        ->and($charges[0]->user_id)->toBe($generation->user_id);
}

beforeEach(function () {
    $this->travelTo(now()->setDateTime(2026, 12, 1, 12, 1, 0));
});

describe('from queued or processing', function () {
    it('accepts a queued object', function () {
        $generation = applyObject(Generation::factory()->create(), 'queued');

        expect($generation->status)->toBe(GenerationStatus::Queued)
            ->and($generation->provider_id)->toBe('gen_01JD8X4Q2W')
            ->and($generation->accepted_at)->not->toBeNull();
    });

    it('moves to processing', function () {
        $generation = applyObject(Generation::factory()->create(), 'processing');

        expect($generation->status)->toBe(GenerationStatus::Processing)
            ->and($generation->started_at?->toIso8601String())->toBe('2026-12-01T12:00:01+00:00');
    });

    it('records the exact cost and one charge on success (AC-3)', function (string $state) {
        $generation = Generation::factory()->{$state}()->create(['provider_id' => 'gen_01JD8X4Q2W']);

        expectSucceededAndCharged(applyObject($generation, 'succeeded'));
    })->with(['accepted', 'processing']);

    it('succeeds straight from an unaccepted generation', function () {
        expectSucceededAndCharged(applyObject(Generation::factory()->create(), 'succeeded'));
    });

    it('charges by the generation\'s own rates, not the cached ones', function () {
        cachePixelforgePricing();
        $rates = ['input_text_tokens' => '5.00', 'input_image_tokens' => '10.00', 'output_tokens' => '50.00', 'reasoning_tokens' => '12.50'];

        $generation = applyObject(Generation::factory()->create(), 'succeeded', ['rates' => $rates]);

        // 45,000 + 1100 × 50,000 + 8,000,000 = 63,045,000; × 1.25
        expect($generation->provider_cost_nano)->toBe(63_045_000)
            ->and($generation->charge_nano)->toBe(78_806_250);
    });

    it('records a provider failure at no cost and with Pixelforge\'s message (AC-4)', function (string $state) {
        $generation = applyObject(Generation::factory()->{$state}()->create(['provider_id' => 'gen_01JD8X4Q2W']), 'failed');

        expect($generation->status)->toBe(GenerationStatus::Failed)
            ->and($generation->failure_source)->toBe(FailureSource::Provider)
            ->and($generation->error_code)->toBe('generation_failed')
            ->and($generation->error_message)->toBe('The model could not produce an image for this prompt. You were not charged.')
            ->and($generation->provider_cost_nano)->toBe(0)
            ->and($generation->charge_nano)->toBe(0)
            ->and($generation->completed_at)->not->toBeNull()
            ->and(CreditEntry::count())->toBe(0);
    })->with(['accepted', 'processing']);

    it('uses a fallback message when Pixelforge sends none', function () {
        $generation = applyObject(Generation::factory()->create(), 'failed', ['error' => null]);

        expect($generation->error_code)->toBe('generation_failed')
            ->and($generation->error_message)->toBe(ApplyGenerationUpdate::PROVIDER_FAILURE_MESSAGE);
    });

    it('leaves a processing generation unchanged by a queued or processing object', function (string $status) {
        $generation = Generation::factory()->processing()->create(['provider_id' => 'gen_01JD8X4Q2W']);
        $startedAt = $generation->started_at?->toIso8601String();

        applyObject($generation, $status);

        expect($generation->status)->toBe(GenerationStatus::Processing)
            ->and($generation->started_at?->toIso8601String())->toBe($startedAt);
    })->with(['queued', 'processing']);

    it('stores a long Pixelforge failure message in full', function () {
        $message = str_repeat('The model could not finish. ', 20).'You were not charged.';

        $generation = applyObject(Generation::factory()->create(), 'failed', ['error' => ['code' => str_repeat('x', 300), 'message' => $message]]);

        expect($generation->error_message)->toBe($message)
            ->and(strlen((string) $generation->error_code))->toBe(250);
    });
});

describe('final generations (AC-6)', function () {
    it('leaves a succeeded generation unchanged', function (string $status) {
        $generation = applyObject(Generation::factory()->create(), 'succeeded');

        applyObject($generation, $status);

        expectSucceededAndCharged($generation->refresh());
    })->with(['queued', 'processing', 'failed', 'succeeded']);

    it('logs a second success that reports a different usage, and changes nothing', function () {
        $generation = applyObject(Generation::factory()->create(), 'succeeded');
        Log::spy();

        applyObject($generation, 'succeeded', ['usage' => ['input_text_tokens' => 9, 'input_image_tokens' => 0, 'output_tokens' => 1100, 'reasoning_tokens' => 700, 'total_tokens' => 1809]]);

        expectSucceededAndCharged($generation->refresh());
        Log::shouldHaveReceived('critical')->withArgs(fn (string $message) => str_contains($message, 'different usage'))->once();
    });

    it('leaves a provider failure unchanged', function (string $status) {
        $generation = applyObject(Generation::factory()->create(), 'failed');

        applyObject($generation, $status);

        expect($generation->refresh()->status)->toBe(GenerationStatus::Failed)
            ->and($generation->failure_source)->toBe(FailureSource::Provider)
            ->and(CreditEntry::count())->toBe(0);
    })->with(['processing', 'succeeded']);
});

describe('overriding an app failure', function () {
    it('takes Pixelforge\'s later result over our own failure', function (string $status, GenerationStatus $expected) {
        $generation = applyObject(Generation::factory()->failedByApp()->create(), $status);

        expect($generation->status)->toBe($expected)
            ->and($generation->provider_id)->toBe('gen_01JD8X4Q2W')
            ->and($generation->failure_source)->toBe($expected === GenerationStatus::Failed ? FailureSource::Provider : null);
    })->with([
        'queued' => ['queued', GenerationStatus::Queued],
        'processing' => ['processing', GenerationStatus::Processing],
        'failed' => ['failed', GenerationStatus::Failed],
    ]);

    it('clears the app failure while the generation runs at Pixelforge', function () {
        $generation = applyObject(Generation::factory()->failedByApp()->create(), 'processing');

        expect($generation->error_code)->toBeNull()
            ->and($generation->error_message)->toBeNull()
            ->and($generation->charge_nano)->toBeNull()
            ->and($generation->completed_at)->toBeNull();
    });

    it('bills an app failure that Pixelforge completed, exactly once', function () {
        $generation = applyObject(Generation::factory()->failedByApp()->create(), 'processing');

        expectSucceededAndCharged(applyObject($generation, 'succeeded'));
    });
});

/** @return list<array{string, int}> the generation's ledger entries as [type, amount], oldest first */
function ledgerOf(Generation $generation): array
{
    return CreditEntry::query()->where('generation_id', $generation->id)->orderBy('id')->get()
        ->map(fn (CreditEntry $entry) => [$entry->type->value, $entry->amount_nano])
        ->all();
}

describe('holds (AC-17)', function () {
    it('releases the hold and charges the actual cost on success', function () {
        $generation = applyObject(Generation::factory()->held()->create(), 'succeeded');

        expect(ledgerOf($generation))->toBe([['hold', -EXAMPLE_ESTIMATE], ['charge', -EXAMPLE_CHARGE], ['release', EXAMPLE_ESTIMATE]]);
    });

    it('releases the hold and charges nothing on a provider failure', function () {
        $generation = applyObject(Generation::factory()->held()->create(), 'failed');

        expect(ledgerOf($generation))->toBe([['hold', -EXAMPLE_ESTIMATE], ['release', EXAMPLE_ESTIMATE]]);
    });

    it('keeps the hold while the generation is unfinished', function (string $status) {
        $generation = applyObject(Generation::factory()->held()->create(), $status);

        expect(ledgerOf($generation))->toBe([['hold', -EXAMPLE_ESTIMATE]]);
    })->with(['queued', 'processing']);

    it('ends an overridden app failure with exactly one release and at most one charge', function (array $statuses, array $expected) {
        $generation = Generation::factory()->failedByApp()->held(released: true)->create();

        foreach ($statuses as $status) {
            $generation = applyObject($generation, $status);
        }

        expect(ledgerOf($generation))->toBe($expected);
    })->with([
        'app failure → success' => [['succeeded'], [['hold', -EXAMPLE_ESTIMATE], ['release', EXAMPLE_ESTIMATE], ['charge', -EXAMPLE_CHARGE]]],
        'app failure → processing → success' => [['processing', 'succeeded'], [['hold', -EXAMPLE_ESTIMATE], ['release', EXAMPLE_ESTIMATE], ['charge', -EXAMPLE_CHARGE]]],
        'app failure → provider failure' => [['failed'], [['hold', -EXAMPLE_ESTIMATE], ['release', EXAMPLE_ESTIMATE]]],
    ]);

    it('releases nothing for a generation that never had a hold', function () {
        $generation = applyObject(Generation::factory()->create(), 'failed');

        expect(ledgerOf($generation))->toBe([]);
    });

    it('releases nothing when a repeated success or failure arrives', function (string $status) {
        $generation = applyObject(Generation::factory()->held()->create(), $status);
        $ledger = ledgerOf($generation);

        applyObject($generation, $status);

        expect(ledgerOf($generation))->toBe($ledger);
    })->with(['succeeded', 'failed']);
});

describe('charges not covered by a hold', function () {
    it('logs nothing when the hold covers the charge', function () {
        Log::spy();

        applyObject(Generation::factory()->held()->create(), 'succeeded');

        Log::shouldNotHaveReceived('warning');
    });

    it('logs a warning when an app failure already released the hold', function () {
        Log::spy();
        $generation = Generation::factory()->failedByApp()->held(released: true)->create();

        applyObject($generation, 'succeeded');

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $message === 'Charge posted without an open hold.'
            && $context['generation_id'] === $generation->id && $context['hold'] === null)->once();
    });

    it('logs a warning when the charge exceeds the hold', function () {
        Log::spy();
        $generation = Generation::factory()->held()->create(['estimated_charge_nano' => EXAMPLE_CHARGE - 1]);

        applyObject($generation, 'succeeded');

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $message === 'Charge exceeds its hold.'
            && $context['charge'] === '0.065056250' && $context['hold'] === '0.065056249')->once();
    });
});

describe('objects that cannot be applied', function () {
    it('throws and changes nothing for a succeeded object it cannot bill exactly', function (array $overrides) {
        Log::spy();
        $generation = Generation::factory()->processing()->create(['provider_id' => 'gen_01JD8X4Q2W']);

        expect(fn () => applyObject($generation, 'succeeded', $overrides))->toThrow(InvalidProviderData::class);

        expect($generation->refresh()->status)->toBe(GenerationStatus::Processing)
            ->and($generation->charge_nano)->toBeNull()
            ->and(CreditEntry::count())->toBe(0);
        Log::shouldHaveReceived('critical')->withArgs(fn (string $message) => str_contains($message, 'cannot bill'))->once();
    })->with([
        'missing token field' => [['usage' => ['input_text_tokens' => 9, 'input_image_tokens' => 0, 'output_tokens' => 1100, 'total_tokens' => 1109]]],
        'null token field' => [['usage' => ['input_text_tokens' => 9, 'input_image_tokens' => null, 'output_tokens' => 1100, 'reasoning_tokens' => 640, 'total_tokens' => 1749]]],
        'wrong total' => [['usage' => ['input_text_tokens' => 9, 'input_image_tokens' => 0, 'output_tokens' => 1100, 'reasoning_tokens' => 640, 'total_tokens' => 1750]]],
        'no usage' => [['usage' => null]],
        'rate with 4 decimals' => [['rates' => ['input_text_tokens' => '5.0001', 'input_image_tokens' => '10.00', 'output_tokens' => '40.00', 'reasoning_tokens' => '12.50']]],
    ]);

    it('ignores an object that carries another uuid', function () {
        Log::spy();
        $generation = Generation::factory()->create();

        applyObject($generation, 'succeeded', ['metadata' => ['generation_id' => 'a0000000-0000-4000-8000-000000000000']]);

        expect($generation->status)->toBe(GenerationStatus::Queued)
            ->and($generation->provider_id)->toBeNull()
            ->and(CreditEntry::count())->toBe(0);
        Log::shouldHaveReceived('critical')->withArgs(fn (string $message) => str_contains($message, 'uuid'))->once();
    });

    it('ignores an object whose provider id differs from the known one', function () {
        Log::spy();
        $generation = Generation::factory()->accepted()->create(['provider_id' => 'gen_other']);

        applyObject($generation, 'succeeded');

        expect($generation->status)->toBe(GenerationStatus::Queued)
            ->and(CreditEntry::count())->toBe(0);
        Log::shouldHaveReceived('critical')->withArgs(fn (string $message) => str_contains($message, 'Second Pixelforge generation'))->once();
    });
});
