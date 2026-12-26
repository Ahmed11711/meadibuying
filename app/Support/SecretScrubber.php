<?php

namespace App\Support;

use Monolog\Formatter\FormatterInterface;
use Monolog\LogRecord;

/** آخر خط دفاع: يمسح أي توكن أو مفتاح من السطر النهائي قبل ما يتكتب في الـ log. */
class SecretScrubber implements FormatterInterface
{
    public function __construct(private FormatterInterface $inner) {}

    public static function scrub(string $text): string
    {
        return preg_replace([
            '/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?(-----END [A-Z ]*PRIVATE KEY-----|$)/s',
            '/\bEAA[A-Za-z0-9]{16,}/',
            '/\bya29\.[A-Za-z0-9_\-.]+/',
            '/(access_token["\']?\s*[=:]\s*["\']?)[^&\s"\',}]+/i',
            '/(Bearer\s+)[A-Za-z0-9_\-.|]+/i',
        ], ['[REDACTED]', '[REDACTED]', '[REDACTED]', '$1[REDACTED]', '$1[REDACTED]'], $text) ?? '[REDACTED]';
    }

    public function format(LogRecord $record): string
    {
        $line = $this->inner->format($record);

        return self::scrub(is_string($line) ? $line : json_encode($line));
    }

    public function formatBatch(array $records): string
    {
        return implode('', array_map($this->format(...), $records));
    }
}
