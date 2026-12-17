<?php

namespace App\Support;

use Carbon\Carbon;
use IntlDateFormatter;

/** Jalali dates in Tehran time, from PHP's intl extension (external gateway panel, /gateway). */
class JalaliDate
{
    public static function format($date, string $pattern = 'yyyy/MM/dd HH:mm'): string
    {
        return $date ? self::formatter($pattern)->format($date->getTimestamp()) : '-';
    }

    /** Start of a day such as 1405/09/25, in Tehran. Null when it is not a real date. */
    public static function parseDay(?string $value): ?Carbon
    {
        $value = strtr(trim((string) $value), array_combine(
            ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '-'],
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '/']
        ));

        if (!preg_match('~^1[34]\d{2}/\d{1,2}/\d{1,2}$~', $value)) {
            return null;
        }

        $timestamp = self::formatter('yyyy/M/d')->parse($value);

        return $timestamp === false ? null : Carbon::createFromTimestamp((int) $timestamp, config('app.timezone'));
    }

    private static function formatter(string $pattern): IntlDateFormatter
    {
        $formatter = new IntlDateFormatter(
            'en_US@calendar=persian', IntlDateFormatter::FULL, IntlDateFormatter::FULL,
            'Asia/Tehran', IntlDateFormatter::TRADITIONAL, $pattern
        );
        $formatter->setLenient(false);

        return $formatter;
    }
}
