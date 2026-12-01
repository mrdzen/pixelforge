<?php

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Services\Pixelforge\Data\Pricing;
use App\Services\Pixelforge\Data\TokenUsage;
use App\Services\Pixelforge\Exceptions\InvalidProviderData;

it('reads the pricing table into integers', function () {
    $pricing = Pricing::fromArray(pixelforgeFixture('pricing'));

    expect($pricing->rates->reasoningNano)->toBe(12_500)
        ->and($pricing->textVarianceBps)->toBe(1500)
        ->and($pricing->charactersPerTextToken)->toBe(4)
        ->and($pricing->tokensPerReferenceImage)->toBe(765)
        ->and($pricing->outputTokens(GenerationSize::Portrait, GenerationQuality::Medium))->toBe(1650)
        ->and($pricing->reasoningMin(GenerationQuality::Medium))->toBe(200)
        ->and($pricing->reasoningMax(GenerationQuality::Medium))->toBe(2000);
});

it('rejects a pricing table it cannot bill exactly', function (Closure $change) {
    $pricing = pixelforgeFixture('pricing');
    $change($pricing);

    Pricing::fromArray($pricing);
})->throws(InvalidProviderData::class)->with([
    'a 4-decimal rate' => [fn (array &$p) => $p['rates']['output_tokens'] = '40.0001'],
    'a missing rate' => [function (array &$p) {
        unset($p['rates']['reasoning_tokens']);
    }],
    'a numeric rate' => [fn (array &$p) => $p['rates']['output_tokens'] = 40],
    'a missing output size' => [function (array &$p) {
        unset($p['tokens']['output']['high']['1024x1536']);
    }],
    'a missing reasoning quality' => [function (array &$p) {
        unset($p['tokens']['reasoning']['low']);
    }],
    'min above max' => [fn (array &$p) => $p['tokens']['reasoning']['low']['min'] = 600],
    'a fractional variance' => [fn (array &$p) => $p['tokens']['text_token_variance'] = 0.15005],
    'a string variance' => [fn (array &$p) => $p['tokens']['text_token_variance'] = '0.15'],
    'zero characters per token' => [fn (array &$p) => $p['tokens']['characters_per_text_token'] = 0],
]);

it('reads the usage of a succeeded generation', function () {
    $usage = TokenUsage::fromArray([
        'input_text_tokens' => 103,
        'input_image_tokens' => 765,
        'output_tokens' => 1100,
        'reasoning_tokens' => 640,
        'total_tokens' => 2608,
    ]);

    expect($usage->total())->toBe(2608);
});

it('refuses usage with a missing field or a wrong total', function (array $usage) {
    TokenUsage::fromArray($usage);
})->throws(InvalidProviderData::class)->with([
    'missing field' => [['input_text_tokens' => 1, 'input_image_tokens' => 0, 'output_tokens' => 1, 'total_tokens' => 2]],
    'null field' => [['input_text_tokens' => 1, 'input_image_tokens' => 0, 'output_tokens' => 1, 'reasoning_tokens' => null, 'total_tokens' => 2]],
    'wrong total' => [['input_text_tokens' => 1, 'input_image_tokens' => 0, 'output_tokens' => 1, 'reasoning_tokens' => 1, 'total_tokens' => 2]],
    'negative' => [['input_text_tokens' => -1, 'input_image_tokens' => 0, 'output_tokens' => 1, 'reasoning_tokens' => 0, 'total_tokens' => 0]],
]);
