<?php

namespace Deva7mad\LaravelCouriersEg\Support;

use Deva7mad\LaravelCouriersEg\Money;

/**
 * Fills a config-only carrier's request templates from the booking. `{receiverName}`, `{sender.phone}`,
 * `{cashOnDelivery}` (major units, a number), `{cashOnDelivery.minor}`, `{trackingNumber}`…
 *
 * A string that is exactly one placeholder keeps the value's type (a number stays a number, null
 * drops the key); placeholders inside longer text are interpolated. Arrays are filled recursively.
 */
final class Template
{
    /**
     * @param  array<mixed>  $template
     * @param  array<string, mixed>  $context
     * @return array<mixed>
     */
    public static function fill(array $template, array $context): array
    {
        $out = [];
        foreach ($template as $key => $value) {
            $filled = is_array($value) ? self::fill($value, $context) : (is_string($value) ? self::value($value, $context) : $value);
            if ($filled !== null) {
                $out[$key] = $filled;
            }
        }

        return $out;
    }

    /** @param  array<string, mixed>  $context */
    public static function value(string $template, array $context): mixed
    {
        if (preg_match('/^\{([\w.]+)\}$/', $template, $m)) {
            return self::lookup($context, $m[1]);
        }

        return preg_replace_callback('/\{([\w.]+)\}/', function (array $m) use ($context) {
            $value = self::lookup($context, $m[1]);

            return is_scalar($value) ? (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value) : '';
        }, $template);
    }

    /**
     * A path template: every placeholder URL-encoded.
     *
     * @param  array<string, mixed>  $context
     */
    public static function path(string $template, array $context): string
    {
        return (string) preg_replace_callback('/\{([\w.]+)\}/', fn (array $m) => rawurlencode((string) self::lookup($context, $m[1])), $template);
    }

    /**
     * The values a template can name: the booking's fields (Money as major units, `.minor` for minor),
     * plus whatever extra the caller adds (trackingNumber, externalId, sender…).
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function context(array $values): array
    {
        $context = [];
        foreach ($values as $key => $value) {
            if ($value instanceof Money) {
                $context[$key] = round($value->minor / 100, 2);
                $context[$key.'.minor'] = $value->minor;
                $context[$key.'.currency'] = $value->currency;
            } else {
                $context[$key] = $value;
            }
        }

        return $context;
    }

    /** @param  array<string, mixed>  $context */
    private static function lookup(array $context, string $path): mixed
    {
        return array_key_exists($path, $context) ? $context[$path] : data_get($context, $path);
    }
}
