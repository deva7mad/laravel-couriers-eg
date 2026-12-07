<?php

namespace Deva7mad\LaravelCouriersEg\Learning;

use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use Deva7mad\LaravelCouriersEg\Events\UnknownStatusSeen;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Turns a carrier's status code into ours, and learns from the codes nobody mapped:
 *
 *   1. your correction in `couriers-eg.status_overrides.<carrier>.<code>` wins;
 *   2. then the adapter's table, built from the carrier's docs;
 *   3. anything else is Unknown, and is remembered (how often, when, the carrier's own words) with a
 *      suggestion read from those words. UnknownStatusSeen fires the first time a code is seen.
 *
 * Suggestions are never applied by themselves: `php artisan couriers:statuses` lists them with the
 * override lines to paste into the config once you've checked them.
 */
class StatusLearner
{
    private const KEY = 'couriers-eg:unknown-statuses';

    /** Read in order: the first family whose words appear wins (Arabic and English). */
    private const WORDS = [
        'returned' => ['returned to', 'returned to shipper', 'rto delivered', 'return delivered', 'تم الارتجاع', 'تم إرجاع', 'عاد للراسل', 'رجع للراسل'],
        'returning' => ['return', 'rto', 'مرتجع', 'ارتجاع', 'إرجاع', 'راجع'],
        'cancelled' => ['cancel', 'ملغي', 'ملغى', 'الغاء', 'إلغاء'],
        'lost' => ['lost', 'missing', 'مفقود'],
        'damaged' => ['damage', 'broken', 'تالف', 'تلف', 'مكسور'],
        'delivery_failed' => ['fail', 'attempt', 'refus', 'reject', 'not available', 'unreachable', 'no answer', 'فشل', 'رفض', 'لم يرد', 'تعذر', 'محاولة'],
        'on_hold' => ['hold', 'held', 'delay', 'reschedul', 'postpon', 'معلق', 'تأجيل', 'مؤجل'],
        'out_for_delivery' => ['out for delivery', 'with courier for delivery', 'on the way to customer', 'خرج للتوصيل', 'جاري التوصيل', 'مع المندوب للتسليم'],
        'delivered' => ['deliver', 'تم التسليم', 'تم التوصيل', 'سلمت', 'استلم العميل'],
        'picked_up' => ['picked', 'pickup', 'collected', 'تم الاستلام من', 'استلام'],
        'in_transit' => ['transit', 'hub', 'sort', 'warehouse', 'arrived', 'depart', 'facility', 'في الطريق', 'مخزن', 'فرز', 'وصل'],
        'created' => ['created', 'new', 'pending', 'booked', 'registered', 'جديد', 'قيد الانتظار', 'تم الإنشاء'],
    ];

    public function __construct(
        private readonly Cache $cache,
        private readonly Config $config,
        private readonly Dispatcher $events,
    ) {}

    /** @param  array<string, TrackingStatus>  $table  the adapter's own mapping */
    public function map(string $carrier, string|int|null $code, array $table, ?string $note = null): TrackingStatus
    {
        $code = (string) $code;
        $override = $this->config->get("couriers-eg.status_overrides.{$carrier}")[$code] ?? null;
        if ($override !== null) {
            return $override instanceof TrackingStatus ? $override : (TrackingStatus::tryFrom((string) $override) ?? TrackingStatus::Unknown);
        }
        if (isset($table[$code])) {
            return $table[$code];
        }
        if ($code !== '' && $this->config->get('couriers-eg.learn_statuses', true)) {
            $this->remember($carrier, $code, $note);
        }

        return TrackingStatus::Unknown;
    }

    /**
     * What has been seen and not mapped, most frequent first.
     *
     * @return list<array{carrier: string, code: string, count: int, first_seen: string, last_seen: string, note: ?string, suggestion: ?string}>
     */
    public function unknown(?string $carrier = null): array
    {
        $rows = [];
        foreach ((array) $this->cache->get(self::KEY, []) as $name => $codes) {
            foreach ($carrier === null || $carrier === $name ? $codes : [] as $code => $row) {
                $rows[] = ['carrier' => $name, 'code' => (string) $code, ...$row, 'suggestion' => self::suggest((string) $code, $row['note'] ?? null)?->value];
            }
        }
        usort($rows, fn (array $a, array $b) => $b['count'] <=> $a['count']);

        return $rows;
    }

    public function forget(?string $carrier = null): void
    {
        if ($carrier === null) {
            $this->cache->forget(self::KEY);

            return;
        }
        $all = (array) $this->cache->get(self::KEY, []);
        unset($all[$carrier]);
        $this->cache->forever(self::KEY, $all);
    }

    /** Our best reading of a carrier's words, for a person to confirm; null when nothing matches. */
    public static function suggest(string $code, ?string $note = null): ?TrackingStatus
    {
        $text = mb_strtolower(str_replace(['_', '-'], ' ', $code.' '.$note));
        foreach (self::WORDS as $status => $words) {
            foreach ($words as $word) {
                if (str_contains($text, $word)) {
                    return TrackingStatus::from($status);
                }
            }
        }

        return null;
    }

    private function remember(string $carrier, string $code, ?string $note): void
    {
        $all = (array) $this->cache->get(self::KEY, []);
        $now = date(DATE_ATOM);
        $first = ! isset($all[$carrier][$code]);
        $row = $all[$carrier][$code] ?? ['count' => 0, 'first_seen' => $now, 'last_seen' => $now, 'note' => null];
        $row['count']++;
        $row['last_seen'] = $now;
        $row['note'] = $note !== null && $note !== '' ? mb_substr($note, 0, 200) : $row['note'];
        $all[$carrier][$code] = $row;
        $this->cache->forever(self::KEY, $all);

        if ($first) {
            $this->events->dispatch(new UnknownStatusSeen($carrier, $code, $row['note'], self::suggest($code, $row['note'])));
        }
    }
}
