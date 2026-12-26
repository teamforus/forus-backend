<?php

namespace App\Helpers;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;

class RecordDate
{
    /**
     * @param mixed $value
     * @param DateTimeZone|null $timezone
     * @return DateTimeImmutable|null
     */
    public static function parse(mixed $value, ?DateTimeZone $timezone = null): ?DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/^(?:\d{4}-\d{2}-\d{2}|\d{2}-\d{2}-\d{4})$/D', $value)) {
            return null;
        }

        $format = $value[4] === '-' ? 'Y-m-d' : 'd-m-Y';
        $date = DateTimeImmutable::createFromFormat('!' . $format, $value, $timezone);

        return $date && $date->format($format) === $value ? $date : null;
    }

    /**
     * @param mixed $value
     * @param CarbonImmutable $referenceDate
     * @return int|null
     */
    public static function completedYearsAt(mixed $value, CarbonImmutable $referenceDate): ?int
    {
        $date = self::parse($value, $referenceDate->getTimezone());

        return $date && $date <= $referenceDate ? $date->diff($referenceDate)->y : null;
    }
}
