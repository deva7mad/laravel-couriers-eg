<?php

namespace Deva7mad\LaravelCouriersEg;

use Illuminate\Support\Number;
use InvalidArgumentException;
use JsonSerializable;

/**
 * An amount in a currency's minor units (piastres, cents). Never a float: prices are
 * stored, compared and summed as integers, and only `format()` divides.
 */
final readonly class Money implements JsonSerializable
{
    private function __construct(public int $minor, public string $currency) {}

    /** In `config('couriers-eg.currency')` (EGP) unless told otherwise. */
    public static function of(int $minor, ?string $currency = null): self
    {
        if ($minor < 0) {
            throw new InvalidArgumentException("An amount can't be negative: {$minor}");
        }

        return new self($minor, $currency ?? (string) config('couriers-eg.currency', 'EGP'));
    }

    /** "149.50" as typed into a form. round(), not a cast: 0.29 * 100 is 28.999… */
    public static function fromDecimal(string $amount, ?string $currency = null): self
    {
        return self::of((int) round((float) $amount * 100), $currency);
    }

    public function times(int $quantity): self
    {
        return new self($this->minor * $quantity, $this->currency);
    }

    public function plus(self $other): self
    {
        return new self($this->minor + $other->minor, $this->currency);
    }

    public function minus(self $other): self
    {
        return new self($this->minor - $other->minor, $this->currency);
    }

    public function isGreaterThan(self $other): bool
    {
        return $this->minor > $other->minor;
    }

    public function decimal(): string
    {
        return number_format($this->minor / 100, 2, '.', '');
    }

    public function format(?string $locale = null): string
    {
        // Whole amounts drop the ".00": EGP 3,499 reads cleaner than EGP 3,499.00.
        // Arabic is written ar_EG: plain 'ar' gives Western digits on newer ICU.
        $locale ??= app()->getLocale();

        return Number::currency(
            $this->minor / 100,
            in: $this->currency,
            locale: $locale === 'ar' ? 'ar_EG' : $locale,
            precision: $this->minor % 100 === 0 ? 0 : 2,
        );
    }

    /** @return array{amount: int, currency: string, formatted: string} */
    public function jsonSerialize(): array
    {
        return ['amount' => $this->minor, 'currency' => $this->currency, 'formatted' => $this->format()];
    }
}
