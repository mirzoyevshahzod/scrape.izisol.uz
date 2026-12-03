<?php

namespace App\Support\CompanyCheck;

use App\Support\CompanyName;

/**
 * Excel'dagi va Mintrans'dagi kompaniya nomlarini solishtiradi.
 *
 * Ikkala nom yuridik shakl va qo'shtirnoqlarsiz, katta harflarda olinadi
 * (CompanyName): ООО "ASAD TRANS SERVICE" va МЧЖ ASAD TRANS SERVICE — bir xil.
 * Mintrans yulduzcha bilan yashirgan nomlarda (X********* M*******) so'zlar
 * soni, har bir so'zning birinchi harfi va uzunligi solishtiriladi.
 */
final class CompanyMatcher
{
    /** Solishtirish uchun nom: OOO "NOMI" -> NOMI; harf/raqam bo'lmasa ("-", "") — bo'sh satr */
    public static function key(?string $name): string
    {
        $formatted = CompanyName::format($name);

        if (preg_match('/^OOO "(.*)"$/u', $formatted, $m)) {
            $formatted = $m[1];
        }

        $key = mb_strtoupper($formatted);
        $key = preg_replace("/[`ʼʻ’‘´]/u", "'", $key);
        $key = preg_replace('/\s*-\s*/u', '-', $key);
        $key = trim(preg_replace('/\s+/u', ' ', $key), " .,;:'\"");

        return preg_match('/[\p{L}\p{N}]/u', $key) ? $key : '';
    }

    /** Kompaniya ko'rsatilmagan ("", "-", "—") */
    public static function isEmpty(?string $name): bool
    {
        return self::key($name) === '';
    }

    public static function sameName(?string $a, ?string $b): bool
    {
        $a = self::key($a);
        $b = self::key($b);

        if ($a === '' || $b === '') {
            return false;
        }

        if ($a === $b) {
            return true;
        }

        if (str_contains($a, '*')) {
            return self::maskedMatches($a, $b);
        }

        if (str_contains($b, '*')) {
            return self::maskedMatches($b, $a);
        }

        return false;
    }

    /** INN'ning faqat raqamlari ("300 687 600" -> "300687600") */
    public static function inn(?string $inn): string
    {
        return preg_replace('/\D/', '', (string) $inn);
    }

    /** Yashirilgan nom: so'zlar soni, har bir so'zning birinchi harfi va uzunligi mos */
    private static function maskedMatches(string $masked, string $name): bool
    {
        $a = explode(' ', $masked);
        $b = explode(' ', $name);

        if (count($a) !== count($b)) {
            return false;
        }

        foreach ($a as $i => $word) {
            if (! str_contains($word, '*')) {
                if ($word !== $b[$i]) {
                    return false;
                }

                continue;
            }

            if (str_contains($b[$i], '*')
                || mb_strlen($word) !== mb_strlen($b[$i])
                || mb_substr($word, 0, 1) !== mb_substr($b[$i], 0, 1)) {
                return false;
            }
        }

        return true;
    }
}
