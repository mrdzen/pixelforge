<?php

namespace App\Services\Pixelforge\Data;

use App\Services\Pixelforge\Exceptions\InvalidProviderData;

/**
 * Token counts of the four billed types — reported by Pixelforge, or estimated by us.
 */
final readonly class TokenUsage
{
    /** The four billed token types, as Pixelforge names them in `usage`, `rates`, and usage days. */
    public const array FIELDS = ['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'];

    public function __construct(
        public int $inputText,
        public int $inputImage,
        public int $output,
        public int $reasoning,
    ) {}

    /**
     * Read the four counts. A missing or non-integer field is an error, never a zero.
     *
     * @param  array<mixed>  $data
     */
    public static function fromCounts(array $data, string $context): self
    {
        return new self(
            ProviderFields::nonNegativeInt($data, 'input_text_tokens', $context),
            ProviderFields::nonNegativeInt($data, 'input_image_tokens', $context),
            ProviderFields::nonNegativeInt($data, 'output_tokens', $context),
            ProviderFields::nonNegativeInt($data, 'reasoning_tokens', $context),
        );
    }

    /**
     * Read the `usage` of a succeeded generation; `total_tokens` must equal the sum of the four.
     *
     * @param  array<mixed>  $usage
     */
    public static function fromArray(array $usage): self
    {
        $tokens = self::fromCounts($usage, 'Usage');
        $total = ProviderFields::nonNegativeInt($usage, 'total_tokens', 'Usage');

        if ($tokens->total() !== $total) {
            throw new InvalidProviderData("Usage total_tokens [{$total}] does not equal the sum of its fields [{$tokens->total()}].");
        }

        return $tokens;
    }

    public function total(): int
    {
        return $this->inputText + $this->inputImage + $this->output + $this->reasoning;
    }
}
