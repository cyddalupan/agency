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

    /**
     * The business date as the user typed it, with the moment the row was
     * actually created underneath it (card 6b0ee003).
     *
     * A `date` column holds no time, so the clock value can only come from
     * created_at. Labelled "recorded" on purpose: for an imported row
     * created_at is the import moment, not when the payment happened, and a
     * bare time invites the client to read it as the latter.
     */
    public static function recorded(?DateTimeInterface $date, ?DateTimeInterface $createdAt): string
    {
        $day = $date === null ? '—' : Carbon::parse($date->format('Y-m-d'))->format('M d, Y');

        if ($createdAt === null) {
            return $day;
        }

        return $day." \u{00B7} recorded ".self::phTime($createdAt, 'g:i A');
    }

    /**
     * Compact date + recorded time for a list column (card "Timestamp").
     *
     * The full recorded() wording ("Dec 03, 2026 · recorded 2:15 PM") is right
     * for a ledger row but too wide for a table that already carries a dozen
     * columns, so the list screens get "Y-m-d H:i" instead -- the card asks for
     * exactly that, and it keeps the column narrow at 1366px.
     *
     * The "recorded" distinction still matters and is NOT dropped: the date
     * half is the business date the user typed, the time half is created_at.
     * They differ on 26,562 of 27,456 agency-7 requests, so this is shown with
     * a title attribute saying which is which rather than in the visible text.
     *
     * @param  \DateTimeInterface|null $date      the business date
     * @param  \DateTimeInterface|null $createdAt when the row was created
     */
    public static function recordedCompact(?DateTimeInterface $date, ?DateTimeInterface $createdAt): string
    {
        $day = $date === null ? '—' : $date->format('Y-m-d');

        if ($createdAt === null || $date === null) {
            return $day;
        }

        return $day.' '.self::phTime($createdAt, 'H:i');
    }

    /**
     * Tooltip text for recordedCompact(), spelling out that the time is the
     * recording time and not the business date's clock.
     */
    public static function recordedCompactTitle(?DateTimeInterface $date, ?DateTimeInterface $createdAt): string
    {
        if ($date === null || $createdAt === null) {
            return '';
        }

        return 'Business date '.$date->format('Y-m-d')
            .' · recorded '.self::phTime($createdAt, 'g:i A');
    }
}
