<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Support;

/**
 * Decides whether activity looks machine-made, from the only signal
 * SprintSync Desktop sends: timing numbers about when the computer's idle
 * clock reset in each 10-minute window (how many gaps, and the 10th, 50th and
 * 90th percentile gap). No keys, mouse positions, apps or sites.
 *
 * People are irregular: typing produces bursts of resets a second or two
 * apart, then pauses of very different lengths, so their gaps spread over
 * a wide range. Keep-awake tools ("mouse jigglers") reset the clock on a beat,
 * even a jittered one. A window is repetitive only when at least 80% of its
 * gaps (10th to 90th percentile) sit within 12% (at least 2 seconds, the
 * sampling precision) of a typical gap of 5 seconds to 10 minutes.
 *
 * One window is never enough: it is kept as evidence only (low). Consecutive
 * repetitive windows with the same beat raise it to medium, then high, and
 * produce one review for the whole period. Beats faster than 5 seconds can't
 * be told apart from continuous genuine input and are never flagged.
 *
 * The thresholds live here on the server, not in the app. The result is
 * "review recommended", never a verdict, and never changes hours.
 */
final class ActivityPattern
{
    public const SUMMARY = 'Activity was unusually repetitive during this period.';

    public const MIN_GAPS = 3;

    public const MIN_GAP_MS = 5_000;

    public const MAX_GAP_MS = 600_000;

    public const BAND_RATIO = 0.12;

    public const BAND_FLOOR_MS = 2_000;

    public const MEDIUM_WINDOWS = 2;

    public const MEDIUM_GAPS = 12;

    public const HIGH_WINDOWS = 3;

    public const HIGH_GAPS = 24;

    public static function isRepetitive(int $gaps, int $p10GapMs, int $medianGapMs, int $p90GapMs): bool
    {
        if ($gaps < self::MIN_GAPS || $medianGapMs < self::MIN_GAP_MS || $medianGapMs > self::MAX_GAP_MS) {
            return false;
        }

        $band = self::band($medianGapMs);

        return $p10GapMs >= $medianGapMs - $band && $p90GapMs <= $medianGapMs + $band;
    }

    public static function sameBeat(int $medianGapMs, int $otherMedianGapMs): bool
    {
        return abs($medianGapMs - $otherMedianGapMs) <= self::band($medianGapMs);
    }

    /**
     * @return 'low'|'medium'|'high'
     */
    public static function confidence(int $windows, int $gaps): string
    {
        return match (true) {
            $windows >= self::HIGH_WINDOWS && $gaps >= self::HIGH_GAPS => 'high',
            $windows >= self::MEDIUM_WINDOWS && $gaps >= self::MEDIUM_GAPS => 'medium',
            default => 'low',
        };
    }

    private static function band(int $medianGapMs): int
    {
        return (int) max(self::BAND_FLOOR_MS, round($medianGapMs * self::BAND_RATIO));
    }
}
