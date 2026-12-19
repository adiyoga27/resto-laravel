<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Translates Y-m-d dates picked by users (in the restaurant's local timezone)
 * into UTC boundaries that match the timestamps stored in the database.
 */
class LocalDate
{
    public static function timezone(): string
    {
        return config('app.local_timezone');
    }

    public static function startOfDayUtc(string $date): Carbon
    {
        return Carbon::parse($date, self::timezone())->startOfDay()->utc();
    }

    public static function endOfDayUtc(string $date): Carbon
    {
        return Carbon::parse($date, self::timezone())->endOfDay()->utc();
    }

    /**
     * Resolve `start_date` / `end_date` from the request as UTC boundaries,
     * defaulting to the local month-to-date.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function rangeFromRequest(Request $request): array
    {
        $startDate = $request->filled('start_date')
            ? self::startOfDayUtc($request->string('start_date'))
            : now(self::timezone())->startOfMonth()->utc();
        $endDate = $request->filled('end_date')
            ? self::endOfDayUtc($request->string('end_date'))
            : now(self::timezone())->endOfDay()->utc();

        return [$startDate, $endDate];
    }

    /**
     * Format a (UTC) moment as a local Y-m-d date string.
     */
    public static function toDateString(Carbon $date): string
    {
        return $date->copy()->setTimezone(self::timezone())->format('Y-m-d');
    }

    /**
     * Format a (UTC) moment as local date and time for exports.
     */
    public static function toDateTimeString(Carbon $date, string $format = 'd/m/Y H:i'): string
    {
        return $date->copy()->setTimezone(self::timezone())->format($format);
    }
}
