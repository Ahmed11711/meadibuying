<?php

namespace App\Services\Meta;

use RuntimeException;

class MetaApiException extends RuntimeException
{
    public function __construct(
        public readonly string $type,      // auth | permission | rate | too_much | version | invalid | transient
        string $message,
        public readonly int $apiCode = 0,
        public readonly int $subcode = 0,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, $apiCode);
    }

    /** أخطاء مفيش فايدة من تكرارها قبل ما المستخدم يصلّح الإعدادات. */
    public function isFatal(): bool
    {
        return in_array($this->type, ['auth', 'permission', 'version'], true);
    }
}
