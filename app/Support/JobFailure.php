<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Throwable;

class JobFailure
{
    /** السبب يظهر على الشاشة من غير ما المستخدم يدور في اللوج. من غير الـ SQL لأن فيه بيانات الحملات. */
    public static function explain(?Throwable $e, string $retryHint): string
    {
        if ($e instanceof MaxAttemptsExceededException) {
            return "الشغل اتقطع أكتر من مرة، غالباً نافذة queue:work اتقفلت وهي شغالة. سيبها مفتوحة و$retryHint.";
        }
        $cause = $e instanceof QueryException ? ($e->getPrevious() ?? $e) : $e;
        $text = $cause ? class_basename($e).': '.mb_substr(SecretScrubber::scrub($cause->getMessage()), 0, 300) : 'سبب غير معروف';

        return "خطأ داخلي في الخطوة دي. التفاصيل: $text";
    }
}
