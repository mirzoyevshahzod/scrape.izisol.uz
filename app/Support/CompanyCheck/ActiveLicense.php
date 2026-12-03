<?php

namespace App\Support\CompanyCheck;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Mintrans litsenziyasi (MintransClient::search() qatori) amaldami:
 *   - "Holati" — "Действующий" (amaldagi), ustidan chizilmagan;
 *   - "Amal qilish muddati" (dd.mm.yyyy) o'tib ketmagan.
 */
final class ActiveLicense
{
    public static function is(array $license, ?CarbonInterface $today = null): bool
    {
        $status = trim((string) ($license['holati'] ?? ''));

        // sayt muddati o'tgan/bekor qilingan litsenziyani ustidan chizib ko'rsatadi
        if (str_contains($status, '(ustidan chizilgan)')) {
            return false;
        }

        if (! preg_match('/^(?:действующ|amaldagi|faol)/iu', $status)) {
            return false;
        }

        $until = trim((string) ($license['muddati'] ?? ''));

        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $until, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            $date = CarbonImmutable::create((int) $m[3], (int) $m[2], (int) $m[1])->startOfDay();

            return $date->gte(($today ?? CarbonImmutable::now())->startOfDay());
        }

        return true;
    }

    /**
     * @param  array<int,array<string,string>>  $licenses
     * @return array<int,array<string,string>>
     */
    public static function filter(array $licenses, ?CarbonInterface $today = null): array
    {
        return array_values(array_filter($licenses, fn ($license) => self::is($license, $today)));
    }
}
