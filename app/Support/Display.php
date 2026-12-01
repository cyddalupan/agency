<?php

namespace App\Support;

use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Display-edge timezone conversion.
 *
 * Storage stays UTC (config/app.php `timezone`, and every row already written).
 * Users are in the Philippines, so anything rendered as a clock time has to be
 * converted here, at the edge — never by changing app.timezone, which would
 * reinterpret every stored timestamp (card 6b0ee1d9).
 *
 * Date-only values (a `date` column, a DATE cast) carry no time and must NOT go
 * through this: converting them would shift some to the previous day.
 */
final class Display
{
    /** The business timezone. Storage remains UTC. */
    public const TZ = 'Asia/Manila';

    /**
     * A UTC timestamp rendered in Manila time.
     *
     * Accepts null and Carbon/DateTime alike so call sites can write
     * `ph_time($model->created_at)` without a null check.
     */
    public static function phTime(?DateTimeInterface $at, string $format = 'M d, Y g:i A'): string
    {
        if ($at === null) {
            return '—';
        }

        $carbon = $at instanceof CarbonInterface
            ? Carbon::instance($at)
            : Carbon::instance(Carbon::parse($at->format('Y-m-d H:i:s'), 'UTC'));

        return $carbon->setTimezone(self::TZ)->format($format);
    }

    /**
     * "Now" in Manila, for print/export headers.
     */
    public static function phNow(string $format = 'M d, Y g:i A'): string
    {
        return Carbon::now(self::TZ)->format($format);
    }
}
