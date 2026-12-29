<?php

namespace Paeire\LaravelDeployWatch\Support;

use Illuminate\Support\Str;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class Text
{
    public const APP = 100;

    public const ENVIRONMENT = 50;

    public const SERVER = 150;

    public const LINE = 255;

    public const NAME = 5000;

    public static function line(?string $value, int $limit = self::LINE): ?string
    {
        $value = mb_scrub((string) $value, 'UTF-8');
        $value = preg_split('/\R/u', trim($value), 2)[0] ?? '';
        $value = trim((string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', '', $value));

        if ($value === '') {
            return null;
        }

        return mb_strlen($value) <= $limit
            ? $value
            : mb_substr($value, 0, $limit - 13).'~'.substr(hash('sha256', $value), 0, 12);
    }

    public static function server(?string $value): ?string
    {
        $value = self::line($value, self::SERVER);

        return $value === null ? null : Str::lower($value);
    }

    public static function url(?string $value): ?string
    {
        $value = (string) $value;

        return strlen($value) <= 2000
            && filter_var($value, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true)
                ? $value
                : null;
    }

    public static function escape(string $value): string
    {
        return OutputFormatter::escape($value);
    }
}
