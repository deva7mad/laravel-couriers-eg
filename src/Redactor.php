<?php

namespace Deva7mad\LaravelCouriersEg;

/**
 * Scrubs what goes into the call log (CallLogger): credentials (keys, passwords, tokens, signatures) and the
 * receiver's personal details (name, phones, email, address, location) become "[redacted]"; long
 * strings (a base64 label) are cut to a note of their size. What's left (references, tracking
 * numbers, statuses, amounts, error messages) is what debugging a carrier actually needs.
 */
final class Redactor
{
    public const MASK = '[redacted]';

    /** Matched against the lower-cased key with separators removed, as a substring. */
    private const SECRET = ['authorization', 'apikey', 'apiaccount', 'password', 'accountpin', 'token', 'secret', 'digest', 'privatekey', 'clientinfo', 'clientid', 'username', 'customercode'];

    private const PERSONAL = [
        'name', 'phone', 'mobile', 'email', 'address', 'street', 'line1', 'line2', 'line3', 'firstline', 'secondline',
        'building', 'floor', 'apartment', 'flats', 'latitude', 'longitude', 'geolocation', 'contact', 'receiver', 'consignee', 'customer',
    ];

    /** Keys kept even though they contain a word above (a carrier's own reference is not personal). */
    private const KEEP = ['businessreference', 'merchantorderreference', 'customerreferencenumber', 'trackingnumber', 'statusname', 'statusenname', 'phasename', 'networkname', 'lastcentername', 'scannetworkname', 'itemname'];

    private const MAX_STRING = 1000;

    public static function scrub(mixed $data): mixed
    {
        if (! is_array($data)) {
            return is_string($data) ? self::trim($data) : $data;
        }
        $out = [];
        foreach ($data as $key => $value) {
            $out[$key] = is_string($key) && self::sensitive($key) ? self::MASK : self::scrub($value);
        }

        return $out;
    }

    public static function sensitive(string $key): bool
    {
        $flat = strtolower(str_replace(['_', '-', ' '], '', $key));
        if (in_array($flat, self::KEEP, true)) {
            return false;
        }
        foreach ([...self::SECRET, ...self::PERSONAL] as $word) {
            if (str_contains($flat, $word)) {
                return true;
            }
        }

        return false;
    }

    private static function trim(string $value): string
    {
        return strlen($value) > self::MAX_STRING ? '['.strlen($value).' bytes omitted]' : $value;
    }
}
