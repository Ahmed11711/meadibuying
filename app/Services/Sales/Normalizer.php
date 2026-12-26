<?php

namespace App\Services\Sales;

use DateTimeImmutable;

/** توحيد صيغة القيم المكتوبة يدوي في الشيت. كلها دوال نقية. */
class Normalizer
{
    /** أرقام عربي لإنجليزي، مسافات زيادة وعلامات اتجاه مخفية. */
    public static function clean(mixed $v): string
    {
        $v = strtr((string) $v, array_combine(
            ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩', '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'],
            [...range('0', '9'), ...range('0', '9')],
        ));

        return trim(preg_replace(['/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '/[\s\x{00A0}]+/u'], ['', ' '], $v) ?? '');
    }

    /** للمقارنة: توحيد الهمزات والتاء المربوطة والياء، وشيل التشكيل. */
    public static function text(mixed $v): string
    {
        $v = mb_strtolower(self::clean($v));
        $v = preg_replace('/[\x{064B}-\x{0652}\x{0640}]/u', '', $v);

        return strtr($v, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']);
    }

    /** 15M = M15، و1ST = ST1، و03TA = TA03. بيرجّع null لو النص مش كود. */
    public static function code(mixed $v): ?string
    {
        $v = mb_strtoupper(preg_replace('/[\s\-_.#\/]+/u', '', self::text($v)));

        return match (1) {
            preg_match('/^(\p{L}{1,10})(\d{1,6})$/u', $v, $m) => $m[1].$m[2],
            preg_match('/^(\d{1,6})(\p{L}{1,10})$/u', $v, $m) => $m[2].$m[1],
            default => null,
        };
    }

    /** مفتاح أي قيمة في عمود المصدر: الكود الموحد، أو النص نفسه لو مش كود. */
    public static function sourceKey(mixed $v): ?string
    {
        $text = self::text($v);

        if ($text === '') {
            return null;
        }
        $codes = self::adKeys((string) $v); // "M15 واتساب" = M15

        return count($codes) === 1 ? $codes[0] : mb_substr($text, 0, 100);
    }

    /** مفاتيح ممكنة من اسم إعلان زي "M15 - بداية سؤال". */
    public static function adKeys(string $name): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', self::clean($name), flags: PREG_SPLIT_NO_EMPTY);
        // "M 15" كود، لكن "إعلان جديد 2026" لأ.
        if (count($parts) <= 2 && $whole = self::code($name)) {
            return [$whole];
        }
        $keys = array_map(self::code(...), $parts);

        return array_values(array_unique(array_filter($keys)));
    }

    /** TA3 وTA03 مش بنعتبرهم واحد تلقائياً، بس بنقترحهم. */
    public static function looseKey(string $key): string
    {
        return preg_replace('/^(\p{L}+)0+(?=\d)/u', '$1', $key);
    }

    /** full | installment | installment_payment | missing */
    public static function payment(mixed $v): string
    {
        $t = str_replace(' ', '', self::text($v));
        if ($t === '') {
            return 'missing';
        }
        // "طيسقت" هي "تقسيط" معكوسة، فبنفحص النص في الاتجاهين.
        foreach ([$t, implode('', array_reverse(mb_str_split($t)))] as $s) {
            if (str_contains($s, 'تكمله') || str_contains($s, 'باقيقسط') || str_contains($s, 'باقيالقسط')) {
                return 'installment_payment';
            }
            if (str_contains($s, 'تقسيط')) {
                return 'installment';
            }
        }

        return 'full';
    }

    public static function price(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return round($v, 2);
        }
        $t = strtr(self::clean($v), ['٫' => '.', '٬' => '', ',' => '']);

        // رقم واحد بس، عشان "500+300" أو "500/1000" يظهروا كمشكلة بدل ما نخمن.
        return preg_match_all('/\d+(?:\.\d+)?/', $t, $m) === 1 ? round((float) $m[0][0], 2) : null;
    }

    /** رقم = serial من جوجل (أيام من 1899-12-30). النص بيتقري يوم/شهر/سنة. */
    public static function date(mixed $v, int $year): ?string
    {
        if (is_int($v) || is_float($v)) {
            $d = $v >= 36526 && $v < 73051 ? (new DateTimeImmutable('1899-12-30'))->modify('+'.(int) $v.' days') : null; // 2000 - 2099

            return $d?->format('Y-m-d');
        }
        $t = self::clean($v);
        if (preg_match('~^(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})(?!\d)~', $t, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('~^(\d{1,2})[-/.\s](\d{1,2})(?:[-/.\s](\d{4}|\d{2}))?(?!\d)~', $t, $m)) {
            [$d, $mo] = [(int) $m[1], (int) $m[2]];
            $y = isset($m[3]) ? (int) $m[3] : $year;
            $y += $y < 100 ? 2000 : 0;
            if ($mo > 12 && $d <= 12) {
                [$d, $mo] = [$mo, $d];
            }
        } else {
            return null;
        }

        return $y >= 2000 && $y < 2100 && checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }

    /** صيغة دولية من غير +. الشيت بياكل الصفر من أول الرقم لو الخانة رقمية. */
    public static function phone(mixed $v): ?string
    {
        $raw = is_float($v) ? sprintf('%.0f', $v) : self::clean($v);
        $d = preg_replace('/^00/', '', preg_replace('/\D+/', '', $raw));

        return match (1) {
            preg_match('/^0?(1[0125]\d{8})$/', $d, $m) => '20'.$m[1],
            preg_match('/^200?(1[0125]\d{8})$/', $d, $m) => '20'.$m[1],
            preg_match('/^[1-9]\d{7,14}$/', $d) => $d,
            default => null,
        };
    }
}
