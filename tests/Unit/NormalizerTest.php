<?php

namespace Tests\Unit;

use App\Services\Sales\Normalizer as N;
use App\Services\Sales\SheetSync;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NormalizerTest extends TestCase
{
    #[DataProvider('codes')]
    public function test_codes(string $in, ?string $out): void
    {
        $this->assertSame($out, N::code($in));
    }

    public static function codes(): array
    {
        return array_map(null, ['15M', 'M15', '1ST', 'st1', '03TA', 'TA03', ' m - 15 ', 'M١٥', "\u{200F}15M", 'TA3', 'صفحة', '15', 'M', 'M15B', ''],
            ['M15', 'M15', 'ST1', 'ST1', 'TA03', 'TA03', 'M15', 'M15', 'M15', 'TA3', null, null, null, null, null]);
    }

    public function test_ad_names_with_extra_words(): void
    {
        $this->assertSame(['M15'], N::adKeys('15M'));
        $this->assertSame(['M15'], N::adKeys('M15 - بداية بسؤال'));
        $this->assertSame([], N::adKeys('إعلان جديد 2026'));
        $this->assertSame('TA3', N::looseKey('TA03'));
        $this->assertSame(['M15', 'M15', 'صفحه الفيس', null], array_map(N::sourceKey(...), ['15M', 'M15 واتساب', 'صفحة الفيس', ' ']));
    }

    #[DataProvider('payments')]
    public function test_payments(string $in, string $out): void
    {
        $this->assertSame($out, N::payment($in));
    }

    public static function payments(): array
    {
        return [['تقسيط', 'installment'], ['طيسقت', 'installment'], [' تقسيـط ', 'installment'], ['تكملة قسط', 'installment_payment'], ['تكمله  قسط', 'installment_payment'],
            ['تكملة تقسيط', 'installment_payment'], ['كامل', 'full'], ['مدفوع', 'full'], ['', 'missing'], ['  ', 'missing']];
    }

    public function test_dates(): void
    {
        $this->assertSame('2026-12-26', N::date(46382, 2026));
        $this->assertSame('2026-12-26', N::date(46382.75, 2026));
        foreach (['26/12/2026', '26-12-26', '٢٦/١٢/٢٠٢٦', '2026-12-26', '26/12', '12/26/2026'] as $v) {
            $this->assertSame('2026-12-26', N::date($v, 2026), $v);
        }
        $this->assertSame('2026-04-03', N::date('3/4/2026', 2026)); // يوم/شهر
        foreach (['31/2/2026', 'امبارح', 5, ''] as $v) {
            $this->assertNull(N::date($v, 2026));
        }
    }

    public function test_prices_never_guess(): void
    {
        $this->assertSame([1200.0, 1200.0, 1200.5, 1200.0, 0.0], array_map(N::price(...), [1200, '1,200 ج.م', '١٢٠٠٫٥', '1200EGP', 0]));
        $this->assertNull(N::price('500+300'));
        $this->assertNull(N::price('مجاني'));
    }

    public function test_phone_formats_become_one(): void
    {
        foreach (['01012345678', 1012345678, 1012345678.0, '+20 101 234 5678', '00201012345678', '٠١٠١٢٣٤٥٦٧٨', '0020 0101 2345678'] as $v) {
            $this->assertSame('201012345678', N::phone($v), (string) $v);
        }
        $this->assertSame('966501234567', N::phone('+966501234567'));
        $this->assertNull(N::phone('0101234'));
    }

    public function test_duplicates(): void
    {
        $r = fn ($n, $p, $type, $date = '2026-12-01', $course = 'A', $price = 100) => ['row_number' => $n, 'phone_key' => $p, 'payment_type' => $type, 'date' => $date, 'course' => $course, 'price' => $price, 'duplicate_of' => null];
        $out = SheetSync::markDuplicates([
            $r(2, 'x', 'installment'), $r(3, 'x', 'installment_payment'), $r(4, 'x', 'installment_payment', '2027-01-01'), // قسط عادي
            $r(5, 'x', 'full', '2026-12-09'), $r(6, 'x', 'full', '2026-12-01', 'B'), $r(7, 'x', 'installment_payment'), $r(8, null, 'full'), $r(9, null, 'full'),
        ]);
        $this->assertSame([null, null, null, 2, null, 3, null, null], array_column($out, 'duplicate_of'));
    }
}
