<?php

namespace Tests\Unit;

use App\Support\CompanyCheck\ActiveLicense;
use App\Support\CompanyCheck\CompanyMatcher;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class CompanyCheckMatcherTest extends TestCase
{
    public function test_same_company_written_differently(): void
    {
        // Excel (autos.xlsx) va Mintrans'dagi haqiqiy yozuvlar
        $this->assertTrue(CompanyMatcher::sameName('ООО "IFTIHOR KIYIM SANOAT"', 'МЧЖ "IFTIHOR KIYIM SANOAT" MAS\'ULIYATI CHEKLANGAN JAMIYAT'));
        $this->assertTrue(CompanyMatcher::sameName('ООО "ASAD TRANS SERVICE"', 'МЧЖ ASAD TRANS SERVICE'));
        $this->assertTrue(CompanyMatcher::sameName('ООО "EURO LOGISTICA"', 'MAS\'ULIYATI CHEKLANGAN JAMIYAT "EURO LOGISTICA" MAS\'ULIYATI CHEKLANGAN JAMIYAT'));
        $this->assertTrue(CompanyMatcher::sameName('ООО  "CARDINAL SIL ROAD"', 'CARDINAL SIL ROAD MCHJ'));
        $this->assertTrue(CompanyMatcher::sameName('"JAHON TRACK LOGISTICS"', 'OOO "jahon track logistics"'));
        $this->assertTrue(CompanyMatcher::sameName('ООО "ALL - FRE - MEN"', 'МЧЖ "ALL-FRE-MEN"'));
    }

    public function test_different_companies(): void
    {
        $this->assertFalse(CompanyMatcher::sameName('ООО "ASAD TRANS"', 'МЧЖ "ASAD TRANS SERVICE"'));
        $this->assertFalse(CompanyMatcher::sameName('ООО "EURO LOGISTICA"', 'МЧЖ "BAXT TRANSPORT"'));
    }

    public function test_masked_mintrans_name(): void
    {
        $this->assertTrue(CompanyMatcher::sameName('ООО "XAMROQULOV MUXTOR XOLMATOVICH"', "O'O'B X********* M***** X**********"));
        $this->assertFalse(CompanyMatcher::sameName('ООО "XAMROQULOV MUXTOR"', "O'O'B X********* M***** X**********")); // so'zlar soni
        $this->assertFalse(CompanyMatcher::sameName('ООО "SAMROQULOV MUXTOR XOLMATOVICH"', "O'O'B X********* M***** X**********")); // birinchi harf
        $this->assertFalse(CompanyMatcher::sameName('ООО "XAMROQULOVV MUXTOR XOLMATOVICH"', "O'O'B X********* M***** X**********")); // uzunlik
    }

    public function test_empty_company(): void
    {
        foreach (['', '-', '—', '  ', '""', null] as $empty) {
            $this->assertTrue(CompanyMatcher::isEmpty($empty));
            $this->assertFalse(CompanyMatcher::sameName($empty, 'МЧЖ "X"'));
        }

        $this->assertFalse(CompanyMatcher::isEmpty('ООО "X"'));
    }

    public function test_inn_digits(): void
    {
        $this->assertSame('300687600', CompanyMatcher::inn(' 300 687 600 '));
        $this->assertSame('', CompanyMatcher::inn(null));
    }

    public function test_only_current_licenses_are_active(): void
    {
        $today = CarbonImmutable::create(2026, 12, 3);
        $license = fn ($status, $until) => ['holati' => $status, 'muddati' => $until];

        $this->assertTrue(ActiveLicense::is($license('Действующий', '22.08.2028'), $today));
        $this->assertTrue(ActiveLicense::is($license('Действующий', '03.12.2026'), $today)); // oxirgi kuni
        $this->assertTrue(ActiveLicense::is($license('Действующий', ''), $today));
        $this->assertFalse(ActiveLicense::is($license('Действующий (ustidan chizilgan)', '22.08.2028'), $today));
        $this->assertFalse(ActiveLicense::is($license('Действующий', '02.12.2026'), $today)); // muddati o'tgan
        $this->assertFalse(ActiveLicense::is($license('Недействующий', '22.08.2028'), $today));
        $this->assertFalse(ActiveLicense::is($license('Приостановлен', '22.08.2028'), $today));
        $this->assertFalse(ActiveLicense::is($license('', '22.08.2028'), $today));

        $this->assertCount(1, ActiveLicense::filter([
            $license('Действующий', '22.08.2028'),
            $license('Действующий (ustidan chizilgan)', '13.08.2025'),
        ], $today));
    }
}
