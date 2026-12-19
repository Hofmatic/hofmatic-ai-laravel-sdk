<?php

declare(strict_types=1);

namespace Hofmatic\AI\Data;

use DateMalformedStringException;
use DateTimeImmutable;
use Hofmatic\AI\Exceptions\ProtocolException;

/** @internal */
final class Fields
{
    public static function text(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) && $data[$key] !== ''
            ? $data[$key]
            : throw self::invalid($key);
    }

    public static function integer(array $data, string $key): int
    {
        return is_int($data[$key] ?? null) ? $data[$key] : throw self::invalid($key);
    }

    public static function number(array $data, string $key): float
    {
        $value = $data[$key] ?? null;

        return is_int($value) || is_float($value) ? $value : throw self::invalid($key);
    }

    public static function array(array $data, string $key): array
    {
        return is_array($data[$key] ?? null) ? $data[$key] : throw self::invalid($key);
    }

    public static function optionalText(array $data, string $key): ?string
    {
        return isset($data[$key]) ? self::text($data, $key) : null;
    }

    public static function date(array $data, string $key): DateTimeImmutable
    {
        $value = self::text($data, $key);
        if (! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})\z/', $value)) {
            throw self::invalid($key);
        }

        try {
            $date = new DateTimeImmutable($value);
        } catch (DateMalformedStringException) {
            throw self::invalid($key);
        }

        $errors = DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) {
            throw self::invalid($key);
        }

        return $date;
    }

    private static function invalid(string $key): ProtocolException
    {
        return new ProtocolException("HofmaticAI returned an invalid {$key} field.");
    }
}
