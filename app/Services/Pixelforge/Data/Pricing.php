<?php

namespace App\Services\Pixelforge\Data;

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Services\Pixelforge\Exceptions\InvalidProviderData;

/**
 * Pixelforge's pricing table (GET /v1/pricing), validated and converted to integers.
 */
final readonly class Pricing
{
    /**
     * @param  array<mixed>  $source  the response as received, which is what gets cached
     * @param  array<string, array<string, int>>  $outputTokens  quality → size → tokens
     * @param  array<string, array{min: int, max: int}>  $reasoningTokens  quality → range
     */
    public function __construct(
        public array $source,
        public Rates $rates,
        public int $charactersPerTextToken,
        public int $textVarianceBps,
        public int $tokensPerReferenceImage,
        private array $outputTokens,
        private array $reasoningTokens,
    ) {}

    /**
     * @param  array<mixed>  $pricing  the decoded GET /v1/pricing response
     */
    public static function fromArray(array $pricing): self
    {
        $rates = Rates::fromArray(ProviderFields::object($pricing, 'rates', 'Pricing'));
        $tokens = ProviderFields::object($pricing, 'tokens', 'Pricing');

        $outputTokens = [];
        $reasoningTokens = [];
        $output = ProviderFields::object($tokens, 'output', 'Pricing');
        $reasoning = ProviderFields::object($tokens, 'reasoning', 'Pricing');

        foreach (GenerationQuality::cases() as $quality) {
            $sizes = ProviderFields::object($output, $quality->value, 'Pricing');

            foreach (GenerationSize::cases() as $size) {
                $outputTokens[$quality->value][$size->value] = ProviderFields::nonNegativeInt($sizes, $size->value, 'Pricing');
            }

            $range = ProviderFields::object($reasoning, $quality->value, 'Pricing');
            $min = ProviderFields::nonNegativeInt($range, 'min', 'Pricing');
            $max = ProviderFields::nonNegativeInt($range, 'max', 'Pricing');

            if ($min > $max) {
                throw new InvalidProviderData("Reasoning range for [{$quality->value}] has min above max.");
            }

            $reasoningTokens[$quality->value] = ['min' => $min, 'max' => $max];
        }

        $charactersPerTextToken = ProviderFields::nonNegativeInt($tokens, 'characters_per_text_token', 'Pricing');

        if ($charactersPerTextToken === 0) {
            throw new InvalidProviderData('characters_per_text_token must be positive.');
        }

        return new self(
            $pricing,
            $rates,
            $charactersPerTextToken,
            self::varianceToBps($tokens['text_token_variance'] ?? null),
            ProviderFields::nonNegativeInt($tokens, 'per_reference_image', 'Pricing'),
            $outputTokens,
            $reasoningTokens,
        );
    }

    public function outputTokens(GenerationSize $size, GenerationQuality $quality): int
    {
        return $this->outputTokens[$quality->value][$size->value];
    }

    public function reasoningMin(GenerationQuality $quality): int
    {
        return $this->reasoningTokens[$quality->value]['min'];
    }

    public function reasoningMax(GenerationQuality $quality): int
    {
        return $this->reasoningTokens[$quality->value]['max'];
    }

    /**
     * Convert the variance (a JSON number such as 0.15) to basis points once, so all
     * later token arithmetic is integer: in floats 20 × 1.15 = 23.000000000000004.
     */
    private static function varianceToBps(mixed $variance): int
    {
        if (! is_int($variance) && ! is_float($variance)) {
            throw new InvalidProviderData('text_token_variance is missing or not a number.');
        }

        $bps = (int) round($variance * 10_000);

        if ($bps < 0 || $bps >= 10_000 || abs($variance * 10_000 - $bps) > 1e-6) {
            throw new InvalidProviderData("text_token_variance [{$variance}] is not a whole number of basis points below 100%.");
        }

        return $bps;
    }
}
