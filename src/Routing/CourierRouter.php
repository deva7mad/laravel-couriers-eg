<?php

namespace Deva7mad\LaravelCouriersEg\Routing;

use Closure;
use Deva7mad\LaravelCouriersEg\CarrierManager;
use Deva7mad\LaravelCouriersEg\Data\Parcel;
use Deva7mad\LaravelCouriersEg\Data\Quote;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Enums\Carrier;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Deva7mad\LaravelCouriersEg\Exceptions\NoCarrierAvailable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * Picks the carrier for a parcel and books it, falling back down the ranking when a carrier fails:
 *
 *   1. ask every candidate carrier for a quote (an aggregator answers one per courier);
 *   2. rule out what can't take it: the rate card says not served / over weight / no price, your
 *      only() filter says no, or the carrier failed transiently a moment ago (cooling down);
 *   3. rank the rest by the strategy (cheapest by default; carriers without a rate card go last);
 *   4. book with the first; on any CarrierException try the next, and put a carrier that was down
 *      on a short cooldown so the next parcels skip it.
 *
 * Immutable: using(), strategy() and only() return a configured copy.
 */
class CourierRouter
{
    /** @var list<string> */
    private array $carriers;

    private Strategy|Closure $strategy;

    private ?Closure $filter = null;

    public function __construct(
        private readonly CarrierManager $couriers,
        private readonly Cache $cache,
        private readonly Config $config,
    ) {
        $this->carriers = array_values((array) $config->get('couriers-eg.routing.carriers', []));
        $this->strategy = Strategy::tryFrom((string) $config->get('couriers-eg.routing.strategy', 'cheapest')) ?? Strategy::Cheapest;
    }

    /** @param  list<Carrier|string>  $carriers  the candidates, in your order of preference */
    public function using(array $carriers): static
    {
        $copy = clone $this;
        $copy->carriers = array_map(fn (Carrier|string $c) => $c instanceof Carrier ? $c->value : $c, array_values($carriers));

        return $copy;
    }

    /**
     * A Strategy, or your own score: `fn (Candidate $c, Parcel $p) => float|int|null`, lowest first,
     * null rules the candidate out.
     */
    public function strategy(Strategy|Closure $strategy): static
    {
        $copy = clone $this;
        $copy->strategy = $strategy;

        return $copy;
    }

    /** Rule candidates out: `fn (Candidate $c, Parcel $p) => bool` (e.g. no FedEx for cash on delivery). */
    public function only(Closure $filter): static
    {
        $copy = clone $this;
        $copy->filter = $filter;

        return $copy;
    }

    /**
     * Every candidate: the usable ones ranked best first, then the ruled-out ones with `skipped` set.
     *
     * @return list<Candidate>
     */
    public function candidates(Parcel $parcel): array
    {
        $usable = $skipped = $cooling = [];
        foreach ($this->collect($parcel) as $order => $candidate) {
            if ($candidate->skipped !== null) {
                $skipped[] = $candidate;
            } elseif ($this->filter && ! ($this->filter)($candidate, $parcel)) {
                $skipped[] = new Candidate($candidate->carrier, $candidate->courier, $candidate->quote, 'rejected');
            } elseif ($this->isCoolingDown($candidate->carrier)) {
                $cooling[] = $candidate;
            } else {
                $usable[$order] = $candidate;
            }
        }

        $ranked = $this->rank($usable, $parcel, $skipped);
        // every usable carrier was down a moment ago: try them anyway rather than give up
        if ($ranked === [] && $cooling !== []) {
            return [...$this->rank($cooling, $parcel, $skipped), ...$skipped];
        }

        return [...$ranked, ...$skipped, ...array_map(fn (Candidate $c) => new Candidate($c->carrier, $c->courier, $c->quote, 'cooling_down'), $cooling)];
    }

    /** The best candidate, or null when nobody can take the parcel. */
    public function choose(Parcel $parcel): ?Candidate
    {
        $best = $this->candidates($parcel)[0] ?? null;

        return $best && $best->skipped === null ? $best : null;
    }

    /**
     * Book with the best candidate, falling back to the next on failure.
     *
     * @throws NoCarrierAvailable when every candidate was ruled out or failed
     */
    public function book(Parcel $parcel, ShipmentRequest $request): RoutedBooking
    {
        $candidates = $this->candidates($parcel);
        $failures = [];
        foreach ($candidates as $candidate) {
            if ($candidate->skipped !== null) {
                continue;
            }
            try {
                $booked = $this->couriers->carrier($candidate->carrier)->createShipment(
                    $candidate->courier ? $request->with(courier: $candidate->courier) : $request
                );

                return new RoutedBooking($candidate, $booked, $failures);
            } catch (CarrierException $e) {
                $failures[$candidate->key()] = $e;
                if ($e->transient) {
                    $this->coolDown($candidate->carrier);
                }
            }
        }

        throw new NoCarrierAvailable($candidates, $failures);
    }

    /** @return list<Candidate> one per carrier, or per courier behind an aggregator, in the given order */
    private function collect(Parcel $parcel): array
    {
        $candidates = [];
        foreach ($this->carrierNames() as $carrier) {
            try {
                $quotes = $this->couriers->carrier($carrier)->quote($parcel);
            } catch (CarrierException) {
                $candidates[] = new Candidate($carrier, null, null); // no rate card / pricing API down: bookable, just unpriced

                continue;
            }
            foreach ($quotes as $quote) {
                $candidates[] = new Candidate($carrier, $quote->courier, $quote, $quote->available ? null : ($quote->reason ?? 'unavailable'));
            }
        }

        return $candidates;
    }

    /**
     * @param  array<int, Candidate>  $usable  keyed by their given order
     * @param  list<Candidate>  $skipped  gets the candidates a custom score rules out
     * @return list<Candidate>
     */
    private function rank(array $usable, Parcel $parcel, array &$skipped): array
    {
        if ($this->strategy instanceof Closure) {
            $scores = [];
            foreach ($usable as $order => $candidate) {
                $score = ($this->strategy)($candidate, $parcel);
                if ($score === null) {
                    $skipped[] = new Candidate($candidate->carrier, $candidate->courier, $candidate->quote, 'rejected');
                    unset($usable[$order]);
                } else {
                    $scores[$order] = $score;
                }
            }
            uksort($usable, fn (int $a, int $b) => [$scores[$a], $a] <=> [$scores[$b], $b]);

            return array_values($usable);
        }

        if ($this->strategy === Strategy::Cheapest) {
            uksort($usable, fn (int $a, int $b) => [! $usable[$a]->isPriced(), self::total($usable[$a]->quote), $a]
                <=> [! $usable[$b]->isPriced(), self::total($usable[$b]->quote), $b]);
        } else {
            ksort($usable);
        }

        return array_values($usable);
    }

    /** @return list<string> */
    private function carrierNames(): array
    {
        if ($this->carriers !== []) {
            return $this->carriers;
        }
        // nothing named: every carrier you have a rate card for
        $priced = array_keys(array_filter((array) $this->config->get('couriers-eg.rate_cards', [])));

        return $priced !== [] ? $priced : throw new \InvalidArgumentException('Name the carriers to route between: using([...]) or couriers-eg.routing.carriers.');
    }

    private static function total(?Quote $quote): int
    {
        return $quote?->total()?->minor ?? PHP_INT_MAX;
    }

    private function isCoolingDown(string $carrier): bool
    {
        return (bool) $this->cache->get("couriers-eg:cooldown:{$carrier}");
    }

    private function coolDown(string $carrier): void
    {
        $seconds = (int) $this->config->get('couriers-eg.routing.cooldown_seconds', 300);
        if ($seconds > 0) {
            $this->cache->put("couriers-eg:cooldown:{$carrier}", true, $seconds);
        }
    }
}
