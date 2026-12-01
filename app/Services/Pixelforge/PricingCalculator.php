<?php

namespace App\Services\Pixelforge;

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Services\Pixelforge\Data\Pricing;
use App\Services\Pixelforge\Data\Rates;
use App\Services\Pixelforge\Data\TokenUsage;
use App\Support\Money;

/**
 * The one place money is computed: tokens × rates, then the markup.
 * The estimate and the actual cost go through the same two methods.
 * Pure and integer-only.
 */
final class PricingCalculator
{
    private const int BPS = 10_000;

    public function providerCost(TokenUsage $usage, Rates $rates): Money
    {
        return Money::ofNano(
            $usage->inputText * $rates->inputTextNano
            + $usage->inputImage * $rates->inputImageNano
            + $usage->output * $rates->outputNano
            + $usage->reasoning * $rates->reasoningNano
        );
    }

    /**
     * The user's charge: provider cost plus the markup, rounded up to a whole nanodollar.
     */
    public function charge(Money $providerCost, int $markupBps): Money
    {
        return Money::ofNano(self::ceilDiv($providerCost->nano * (self::BPS + $markupBps), self::BPS));
    }

    /**
     * The most a generation can cost: text tokens +variance, the quality's maximum
     * reasoning; output and reference-image tokens are exact.
     */
    public function worstCaseUsage(Pricing $pricing, int $characters, GenerationSize $size, GenerationQuality $quality, int $references): TokenUsage
    {
        return $this->boundUsage($pricing, $characters, $size, $quality, $references, worst: true);
    }

    /**
     * The least a generation can cost: text tokens −variance, the quality's minimum reasoning.
     */
    public function bestCaseUsage(Pricing $pricing, int $characters, GenerationSize $size, GenerationQuality $quality, int $references): TokenUsage
    {
        return $this->boundUsage($pricing, $characters, $size, $quality, $references, worst: false);
    }

    /**
     * User charges for the worst and the best case at the pricing table's rates.
     *
     * @param  int  $characters  Unicode code points of the trimmed prompt
     */
    public function estimate(Pricing $pricing, int $characters, GenerationSize $size, GenerationQuality $quality, int $references, int $markupBps): Estimate
    {
        $max = $this->worstCaseUsage($pricing, $characters, $size, $quality, $references);
        $min = $this->bestCaseUsage($pricing, $characters, $size, $quality, $references);

        return new Estimate(
            max: $this->charge($this->providerCost($max, $pricing->rates), $markupBps),
            min: $this->charge($this->providerCost($min, $pricing->rates), $markupBps),
        );
    }

    private function boundUsage(Pricing $pricing, int $characters, GenerationSize $size, GenerationQuality $quality, int $references, bool $worst): TokenUsage
    {
        $baseText = self::ceilDiv($characters, $pricing->charactersPerTextToken);

        return new TokenUsage(
            inputText: $worst
                ? self::ceilDiv($baseText * (self::BPS + $pricing->textVarianceBps), self::BPS)
                : intdiv($baseText * (self::BPS - $pricing->textVarianceBps), self::BPS),
            inputImage: $references * $pricing->tokensPerReferenceImage,
            output: $pricing->outputTokens($size, $quality),
            reasoning: $worst ? $pricing->reasoningMax($quality) : $pricing->reasoningMin($quality),
        );
    }

    /** Ceiling division of non-negative integers. */
    private static function ceilDiv(int $numerator, int $denominator): int
    {
        return intdiv($numerator + $denominator - 1, $denominator);
    }
}
