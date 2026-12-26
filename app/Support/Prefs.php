<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** إعدادات الحساب والقرار اللي المستخدم بيعدلها من الواجهة. */
class Prefs
{
    public const RULES = [
        'target_cpa' => null,      // تكلفة البيع المستهدفة. من غيرها مفيش قرار.
        'min_spend' => null,       // أقل صرف قبل الحكم. فاضي = نفس تكلفة البيع المستهدفة.
        'scale_pct' => 80,         // زوّد لو التكلفة أقل من أو تساوي النسبة دي من المستهدف
        'stop_pct' => 150,         // وقّف لو وصلت النسبة دي
        'min_orders' => 2,         // أقل أوردرات قبل "زوّد"
        'max_frequency' => 3,
        'cpa_rise_pct' => 30,      // تنبيه لو التكلفة زادت النسبة دي عن الأسبوع اللي قبله
    ];

    public static function get(string $key, mixed $default = null): mixed
    {
        $v = DB::table('preferences')->where('key', $key)->value('value');

        return $v === null ? $default : json_decode($v, true);
    }

    public static function put(string $key, mixed $value): void
    {
        DB::table('preferences')->upsert([['key' => $key, 'value' => json_encode($value, JSON_UNESCAPED_UNICODE)]], ['key'], ['value']);
    }

    public static function rules(): array
    {
        return array_replace(self::RULES, array_intersect_key(self::get('rules', []), self::RULES));
    }
}
