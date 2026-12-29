<?php

namespace InnoGE\LaravelMsGraphMail;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * The data types of Exchange message properties, named the way the Graph API expects them.
 */
enum ExchangePropertyType: string
{
    case Text = 'String';
    case Integer = 'Integer';
    case Boolean = 'Boolean';
    case Binary = 'Binary';
    case Time = 'SystemTime';

    /**
     * Converts a header value to this type, or returns null when that's not possible.
     */
    public function convert(string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        return match ($this) {
            self::Text => $value,
            self::Integer => $this->toInteger($value),
            self::Boolean => $this->toBoolean($value),
            self::Binary => base64_decode($value, true) === false ? null : $value,
            self::Time => $this->toUtc($value),
        };
    }

    /**
     * Exchange stores 32-bit integers, and the Graph API rejects the whole mail when a number is larger.
     */
    private function toInteger(string $value): ?string
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2_147_483_647]]);

        return $integer === false ? null : (string) $integer;
    }

    private function toBoolean(string $value): ?string
    {
        $boolean = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return match ($boolean) {
            true => 'true',
            false => 'false',
            null => null,
        };
    }

    private function toUtc(string $value): ?string
    {
        try {
            return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        } catch (Exception) {
            return null;
        }
    }
}
