<?php

namespace Deva7mad\LaravelCouriersEg\Carriers;

use Deva7mad\LaravelCouriersEg\CarrierHttp;
use Deva7mad\LaravelCouriersEg\CarrierManager;
use Deva7mad\LaravelCouriersEg\Contracts\ShippingProvider;
use Deva7mad\LaravelCouriersEg\Data\BookedShipment;
use Deva7mad\LaravelCouriersEg\Data\Parcel;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Enums\Carrier;
use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Deva7mad\LaravelCouriersEg\Learning\StatusLearner;
use Deva7mad\LaravelCouriersEg\Money;
use Deva7mad\LaravelCouriersEg\Pricing\RateCard;
use Deva7mad\LaravelCouriersEg\Support\PlaceName;
use Illuminate\Http\Client\Response;

/**
 * What every adapter shares: its carrier, the settings of the environment it runs in (sandbox or
 * production, already chosen by CarrierSettings), the logging HTTP client, and the status lookup.
 */
abstract class CarrierProvider implements ShippingProvider
{
    /** @param  array<string, mixed>  $settings  CarrierSettings::for(): the environment's keys plus the carrier's shared keys */
    public function __construct(
        protected readonly Carrier $carrier,
        protected readonly array $settings,
        protected readonly CarrierHttp $http,
    ) {}

    /** A setting the call can't go without: missing means the carrier isn't set up for this environment. */
    protected function setting(string $key): string
    {
        $value = $this->settings[$key] ?? null;
        if ($value === null || $value === '') {
            throw CarrierException::notConfigured($this->carrier->value);
        }

        return (string) $value;
    }

    protected function optional(string $key): ?string
    {
        $value = $this->settings[$key] ?? null;

        return $value === null || $value === '' ? null : (string) $value;
    }

    /**
     * Who hands the parcel over: the request's own sender, else the settings' one.
     *
     * @return array<string, mixed>
     */
    protected function senderOf(ShipmentRequest $request): array
    {
        return (array) ($request->sender ?? $this->settings['sender'] ?? []);
    }

    protected function url(string $path): string
    {
        return rtrim($this->setting('base_url'), '/').'/'.ltrim($path, '/');
    }

    /**
     * From the contract's rate card (the `rate_card` setting, see config('couriers-eg.rate_cards')), the same whether the
     * carrier is booked through its API or by hand. A carrier without one has no price here.
     */
    public function quote(Parcel $parcel): array
    {
        $card = RateCard::for($this->carrier, $this->settings['rate_card'] ?? null);

        return $card ? [$card->quote($parcel)] : throw CarrierException::notImplemented($this->carrier->value, 'quote');
    }

    public function createReturnPickup(ShipmentRequest $request): BookedShipment
    {
        throw CarrierException::notImplemented($this->carrier->value, 'createReturnPickup');
    }

    /** Whether this adapter can book a return pickup (createReturnPickup is more than the default refusal). */
    public static function booksReturnPickups(): bool
    {
        return false;
    }

    public function webhookAcknowledgement(): ?array
    {
        return null;
    }

    /**
     * Ours for a carrier code: your override (couriers-eg.status_overrides), else the carrier's table,
     * else Unknown, which StatusLearner remembers with a suggested mapping for an admin to confirm.
     */
    public static function mapStatus(string|int|null $code, ?string $note = null): TrackingStatus
    {
        $carrier = static::carrierKey();
        if ($carrier !== null && function_exists('app') && app()->bound(StatusLearner::class)) {
            return app(StatusLearner::class)->map($carrier, $code, static::statusMap(), $note);
        }

        return static::statusMap()[(string) $code] ?? TrackingStatus::Unknown;
    }

    /** The carrier this adapter class is the built-in adapter of (null for ManualProvider and subclasses you write). */
    protected static function carrierKey(): ?string
    {
        foreach (Carrier::cases() as $carrier) {
            if (CarrierManager::adapter($carrier) === static::class) {
                return $carrier->value;
            }
        }

        return null;
    }

    /** The carrier's APIs take amounts as decimal numbers in the currency's major unit. */
    protected function major(Money $money): float
    {
        return round($money->minor / 100, 2);
    }

    /** A place name with Arabic spelling evened out (أ/إ/آ → ا, ة → ه, ى → ي, no diacritics) and brackets dropped, for matching a typed town to a carrier's list. */
    protected static function plainPlaceName(string $name): string
    {
        return PlaceName::plain($name);
    }

    /** Text cut to a carrier's field length on a word, marked "…" when shortened. */
    protected static function shorten(string $text, int $max): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max - 1);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space !== false && $space > $max / 2 ? mb_substr($cut, 0, $space) : $cut, ' ,.-/—').'…';
    }

    /** Non-empty parts joined: the waybill note (when there is one) ahead of the text. */
    protected static function noted(string $note, string $text, string $separator = ' — '): string
    {
        return implode($separator, array_filter([trim($note), trim($text)], fn (string $part) => $part !== ''));
    }

    /** A 4xx: the carrier refused, trying again won't help. Its message (never our payload) goes to the admin. */
    protected function refused(Response $response, string $operation, ?string $message = null): CarrierException
    {
        $message ??= (string) ($response->json('message') ?? $response->json('msg') ?? $response->json('detail') ?? $response->json('ErrorDescription') ?? 'HTTP '.$response->status());

        return CarrierException::refused("{$this->carrier->value} {$operation}: ".mb_substr($message, 0, 300));
    }
}
