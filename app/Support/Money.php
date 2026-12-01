<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * An exact amount of US dollars, held as integer nanodollars (1 USD = 10^9).
 *
 * The only place that parses or formats money. No float ever touches an amount:
 * strings are parsed digit by digit and display rounding is integer arithmetic.
 */
final readonly class Money
{
    private const int NANO_PER_USD = 1_000_000_000;

    /** Nanodollars in one display unit of 4 decimals ($0.0001). */
    private const int NANO_PER_DISPLAY_UNIT = 100_000;

    private function __construct(public int $nano) {}

    public static function ofNano(int $nano): self
    {
        return new self($nano);
    }

    public static function zero(): self
    {
        return new self(0);
    }

    /**
     * An aggregate read from the database. Postgres returns SUM() of a bigint as a
     * numeric string and an empty SUM() as null; both are turned into an integer here.
     */
    public static function fromDatabaseSum(int|string|null $sum): self
    {
        if ($sum === null) {
            return self::zero();
        }

        if (is_int($sum)) {
            return new self($sum);
        }

        if (preg_match('/^-?\d{1,18}$/', $sum) !== 1) {
            throw new InvalidArgumentException("Not an integer amount of nanodollars: [{$sum}].");
        }

        return new self((int) $sum);
    }

    /**
     * Parse an exact decimal USD string such as Pixelforge's cost_usd ("0.373875000").
     */
    public static function parseUsd(string $usd): self
    {
        if (preg_match('/^(-?)(\d{1,9})(?:\.(\d{1,9}))?$/', $usd, $m) !== 1) {
            throw new InvalidArgumentException("Not an exact USD amount with at most 9 decimals: [{$usd}].");
        }

        $nano = (int) $m[2] * self::NANO_PER_USD + (int) str_pad($m[3] ?? '', 9, '0');

        return new self($m[1] === '-' ? -$nano : $nano);
    }

    /**
     * Convert a provider rate in USD per 1M tokens ("12.50") into whole nanodollars
     * per token (12500). A rate that is not a whole number of nanodollars per token
     * — more than 3 significant decimals — throws instead of being rounded.
     */
    public static function ratePerToken(string $usdPerMillionTokens): int
    {
        if (preg_match('/^(\d{1,9})(?:\.(\d+))?$/', $usdPerMillionTokens, $m) !== 1) {
            throw new InvalidArgumentException("Not a decimal USD rate: [{$usdPerMillionTokens}].");
        }

        $decimals = rtrim($m[2] ?? '', '0');

        if (strlen($decimals) > 3) {
            throw new InvalidArgumentException(
                "Rate [{$usdPerMillionTokens}] has more than 3 decimals and cannot be billed exactly in nanodollars per token."
            );
        }

        // USD per 1M tokens × 10^9 nano / 10^6 tokens = USD × 1000 nanodollars per token.
        return (int) $m[1] * 1000 + (int) str_pad($decimals, 3, '0');
    }

    public function plus(self $other): self
    {
        return new self($this->nano + $other->nano);
    }

    public function minus(self $other): self
    {
        return new self($this->nano - $other->nano);
    }

    public function negate(): self
    {
        return new self(-$this->nano);
    }

    public function equals(self $other): bool
    {
        return $this->nano === $other->nano;
    }

    public function isZero(): bool
    {
        return $this->nano === 0;
    }

    public function isNegative(): bool
    {
        return $this->nano < 0;
    }

    public function lessThan(self $other): bool
    {
        return $this->nano < $other->nano;
    }

    /** The exact amount with all 9 decimals, without a currency sign: "0.373875000". */
    public function exact(): string
    {
        $abs = abs($this->nano);

        return ($this->nano < 0 ? '-' : '')
            .intdiv($abs, self::NANO_PER_USD)
            .'.'
            .str_pad((string) ($abs % self::NANO_PER_USD), 9, '0', STR_PAD_LEFT);
    }

    /** For amounts the user pays (estimates, charges): rounded up to 4 decimals. */
    public function formatRoundedUp(): string
    {
        return $this->formatUnits($this->displayUnits(roundUp: true));
    }

    /** For amounts the user has (balances): rounded down to 4 decimals. */
    public function formatRoundedDown(): string
    {
        return $this->formatUnits($this->displayUnits(roundUp: false));
    }

    /**
     * The shape every amount takes on its way to the browser.
     *
     * @return array{formatted: string, exact: string}
     */
    public function toAmount(bool $roundUp): array
    {
        return [
            'formatted' => $roundUp ? $this->formatRoundedUp() : $this->formatRoundedDown(),
            'exact' => $this->exact(),
        ];
    }

    /**
     * The exact amount in the same shape, unrounded, with all 9 decimals.
     *
     * @return array{formatted: string, exact: string}
     */
    public function toExactAmount(): array
    {
        $exact = $this->exact();

        return [
            'formatted' => str_starts_with($exact, '-') ? '-$'.substr($exact, 1) : '$'.$exact,
            'exact' => $exact,
        ];
    }

    /** Whole display units ($0.0001), rounded towards +∞ (up) or −∞ (down). */
    private function displayUnits(bool $roundUp): int
    {
        $units = intdiv($this->nano, self::NANO_PER_DISPLAY_UNIT); // truncates towards zero
        $hasRemainder = $this->nano % self::NANO_PER_DISPLAY_UNIT !== 0;

        if ($hasRemainder && $roundUp && $this->nano > 0) {
            return $units + 1;
        }

        if ($hasRemainder && ! $roundUp && $this->nano < 0) {
            return $units - 1;
        }

        return $units;
    }

    private function formatUnits(int $units): string
    {
        $abs = abs($units);

        return ($units < 0 ? '-' : '')
            .'$'.intdiv($abs, 10_000)
            .'.'.str_pad((string) ($abs % 10_000), 4, '0', STR_PAD_LEFT);
    }
}
