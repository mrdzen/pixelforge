<?php

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Services\Pixelforge\Data\Pricing;
use App\Services\Pixelforge\Data\Rates;
use App\Services\Pixelforge\Data\TokenUsage;
use App\Services\Pixelforge\PricingCalculator;
use App\Support\Money;

beforeEach(function () {
    $this->pricing = Pricing::fromArray(pixelforgeFixture('pricing'));
    $this->calculator = new PricingCalculator;
});

it('reproduces the docs worked example: 0.373875000', function () {
    // high, 1536x1024, 400-character prompt, 2 reference images, maximum tokens.
    $usage = $this->calculator->worstCaseUsage($this->pricing, 400, GenerationSize::Landscape, GenerationQuality::High, 2);

    expect([$usage->inputText, $usage->inputImage, $usage->output, $usage->reasoning])
        ->toBe([115, 1530, 6450, 8000])
        ->and($this->calculator->providerCost($usage, $this->pricing->rates)->exact())
        ->toBe('0.373875000');
});

it('computes the minimum token counts', function () {
    $usage = $this->calculator->bestCaseUsage($this->pricing, 400, GenerationSize::Landscape, GenerationQuality::High, 2);

    expect([$usage->inputText, $usage->inputImage, $usage->output, $usage->reasoning])
        ->toBe([85, 1530, 6450, 1000]);
});

it('turns a base of 20 text tokens into exactly 23 and 17, without float drift', function () {
    // 80 characters → 20 base tokens. In floats 20 × 1.15 = 23.000000000000004, which ceil makes 24.
    $max = $this->calculator->worstCaseUsage($this->pricing, 80, GenerationSize::Square, GenerationQuality::Low, 0);
    $min = $this->calculator->bestCaseUsage($this->pricing, 80, GenerationSize::Square, GenerationQuality::Low, 0);

    expect($max->inputText)->toBe(23)
        ->and($min->inputText)->toBe(17);
});

it('rounds the base text tokens up per started token', function (int $characters, int $max, int $min) {
    $worst = $this->calculator->worstCaseUsage($this->pricing, $characters, GenerationSize::Square, GenerationQuality::Low, 0);
    $best = $this->calculator->bestCaseUsage($this->pricing, $characters, GenerationSize::Square, GenerationQuality::Low, 0);

    expect([$worst->inputText, $best->inputText])->toBe([$max, $min]);
})->with([
    'empty' => [0, 0, 0],
    'one character' => [1, 2, 0],      // base 1: ceil(1.15) = 2, floor(0.85) = 0
    'four characters' => [4, 2, 0],
    'five characters' => [5, 3, 1],    // base 2: ceil(2.3) = 3, floor(1.7) = 1
    'maximum prompt' => [4000, 1150, 850],
]);

it('adds the markup and rounds the charge up to a whole nanodollar', function (int $cost, int $markupBps, int $charge) {
    expect($this->calculator->charge(Money::ofNano($cost), $markupBps)->nano)->toBe($charge);
})->with([
    'worked example' => [373_875_000, 2500, 467_343_750],
    'exact' => [4, 2500, 5],
    'one nano rounds up' => [1, 2500, 2],
    'three nanos round up' => [3, 2500, 4],
    'zero' => [0, 2500, 0],
    'no markup' => [7, 0, 7],
]);

it('estimates the worst and best user charge', function () {
    $estimate = $this->calculator->estimate($this->pricing, 400, GenerationSize::Landscape, GenerationQuality::High, 2, 2500);

    // min: 85×5000 + 1530×10000 + 6450×40000 + 1000×12500 = 286,225,000 → ×1.25
    expect($estimate->max->exact())->toBe('0.467343750')
        ->and($estimate->min->exact())->toBe('0.357781250');
});

it('costs reported usage at the generation’s own rates', function () {
    $usage = new TokenUsage(inputText: 103, inputImage: 0, output: 1100, reasoning: 640);
    $rates = Rates::fromArray([
        'input_text_tokens' => '5.00',
        'input_image_tokens' => '10.00',
        'output_tokens' => '40.00',
        'reasoning_tokens' => '12.50',
    ]);

    // 103×5000 + 1100×40000 + 640×12500 = 515,000 + 44,000,000 + 8,000,000
    expect($this->calculator->providerCost($usage, $rates)->exact())->toBe('0.052515000');
});
