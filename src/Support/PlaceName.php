<?php

namespace Deva7mad\LaravelCouriersEg\Support;

/**
 * Place names as people type them and carriers list them, evened out for comparison. `plain()` evens the
 * spelling (أ/إ/آ → ا, ة → ه, ى → ي, marks, brackets, spacing); `loose()` also drops the article and the
 * words that only say what kind of place it is (مدينة, مركز, قرية, حي, city, district), so "مدينة دمياط
 * الجديدة" and "دمياط الجديده" meet.
 */
final class PlaceName
{
    private const KIND_WORDS = ['مدينه', 'مركز', 'قريه', 'حي', 'عزبه', 'نجع', 'كفر ال', 'city', 'district', 'markaz', 'center', 'centre', 'village', 'el', 'al'];

    public static function plain(string $name): string
    {
        $name = preg_replace('/\([^)]*\)/u', ' ', mb_strtolower($name));
        $name = preg_replace('/[\x{064B}-\x{0652}\x{0640}\x{0621}]/u', '', $name);
        $name = strtr($name, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ؤ' => 'و', 'ئ' => 'ي']);

        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name));
    }

    public static function loose(string $name): string
    {
        $words = array_filter(explode(' ', self::plain($name)), fn (string $word) => ! in_array($word, self::KIND_WORDS, true));
        $words = array_map(fn (string $word) => mb_strlen($word) > 3 && str_starts_with($word, 'ال') ? mb_substr($word, 2) : $word, $words);

        return implode(' ', $words);
    }

    /**
     * The one candidate the typed name means: the same plain name first, else the same loose name when only
     * one candidate has it. Never a partial match ("Cairo" is not "Cairo Airport"); two loose matches are none.
     *
     * @template T
     *
     * @param  iterable<T>  $candidates
     * @param  callable(T): list<string|null>  $names  every name a candidate goes by
     * @return T|null
     */
    public static function match(string $typed, iterable $candidates, callable $names): mixed
    {
        $plain = self::plain($typed);
        $loose = self::loose($typed);
        if ($plain === '') {
            return null;
        }
        $looseMatches = [];
        foreach ($candidates as $candidate) {
            $own = array_filter($names($candidate), fn ($n) => is_string($n) && $n !== '');
            if (in_array($plain, array_map(self::plain(...), $own), true)) {
                return $candidate;
            }
            if ($loose !== '' && in_array($loose, array_map(self::loose(...), $own), true)) {
                $looseMatches[] = $candidate;
            }
        }

        return count($looseMatches) === 1 ? $looseMatches[0] : null;
    }
}
