<?php

namespace App\Services\Pixelforge\Data;

use App\Services\Pixelforge\Exceptions\InvalidProviderData;
use App\Support\Money;
use Closure;
use InvalidArgumentException;

/**
 * Strict readers for fields of Pixelforge responses. A missing or mistyped value
 * throws InvalidProviderData; nothing is defaulted.
 */
final class ProviderFields
{
    /**
     * @param  array<mixed>  $data
     */
    public static function nonNegativeInt(array $data, string $key, string $context): int
    {
        $value = $data[$key] ?? null;

        if (! is_int($value) || $value < 0) {
            throw new InvalidProviderData("{$context}: field [{$key}] is missing or not a non-negative integer.");
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public static function object(array $data, string $key, string $context): array
    {
        $value = $data[$key] ?? null;

        if (! is_array($value)) {
            throw new InvalidProviderData("{$context}: field [{$key}] is missing or not an object.");
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $data
     */
    public static function string(array $data, string $key, string $context): string
    {
        $value = $data[$key] ?? null;

        if (! is_string($value)) {
            throw new InvalidProviderData("{$context}: field [{$key}] is missing or not a string.");
        }

        return $value;
    }

    /**
     * Run a Money parser on provider data, reporting a malformed amount as InvalidProviderData.
     *
     * @template T
     *
     * @param  Closure(): T  $parse
     * @return T
     */
    public static function money(Closure $parse): mixed
    {
        try {
            return $parse();
        } catch (InvalidArgumentException $e) {
            throw new InvalidProviderData($e->getMessage(), previous: $e);
        }
    }

    /** @return int nanodollars per token */
    public static function rate(string $usdPerMillionTokens): int
    {
        return self::money(fn () => Money::ratePerToken($usdPerMillionTokens));
    }
}
