<?php

namespace SabiraKhan\EloquentMcp\Support;

use InvalidArgumentException;

class DatePeriod
{
    public const PERIODS = ['day', 'week', 'month', 'year'];

    public static function expression(string $driver, string $column, string $period): string
    {
        return match ($driver) {
            'sqlite' => match ($period) {
                'day' => "strftime('%Y-%m-%d', {$column})",
                'week' => "date({$column}, 'weekday 0', '-6 days')",
                'month' => "strftime('%Y-%m', {$column})",
                'year' => "strftime('%Y', {$column})",
            },
            'mysql', 'mariadb' => match ($period) {
                'day' => "DATE_FORMAT({$column}, '%Y-%m-%d')",
                'week' => "DATE_FORMAT(DATE_SUB({$column}, INTERVAL WEEKDAY({$column}) DAY), '%Y-%m-%d')",
                'month' => "DATE_FORMAT({$column}, '%Y-%m')",
                'year' => "DATE_FORMAT({$column}, '%Y')",
            },
            'pgsql' => match ($period) {
                'day' => "to_char({$column}, 'YYYY-MM-DD')",
                'week' => "to_char(date_trunc('week', {$column}), 'YYYY-MM-DD')",
                'month' => "to_char({$column}, 'YYYY-MM')",
                'year' => "to_char({$column}, 'YYYY')",
            },
            default => throw new InvalidArgumentException("Grouping by period is not supported on the {$driver} driver."),
        };
    }
}
