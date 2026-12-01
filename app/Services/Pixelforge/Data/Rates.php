<?php

namespace App\Services\Pixelforge\Data;

/**
 * Pixelforge's per-token rates, in whole nanodollars per token.
 */
final readonly class Rates
{
    public function __construct(
        public int $inputTextNano,
        public int $inputImageNano,
        public int $outputNano,
        public int $reasoningNano,
    ) {}

    /**
     * @param  array<mixed>  $rates  the provider's `rates` object: decimal strings in USD per 1M tokens
     */
    public static function fromArray(array $rates): self
    {
        $rate = fn (string $key): int => ProviderFields::rate(ProviderFields::string($rates, $key, 'Rates'));

        return new self(
            $rate('input_text_tokens'),
            $rate('input_image_tokens'),
            $rate('output_tokens'),
            $rate('reasoning_tokens'),
        );
    }
}
