<?php

namespace App\Support\Exports;

/** Presentation-only marker from the Weekly workbook query. */
final class WeeklyReviewComment
{
    public const string PERIOD_ONLY_REASON = 'PERIOD_CHANGE_ONLY';

    public static function isPeriodOnly(?string $classification, ?string $reason): bool
    {
        return $classification === 'NEEDS_REVIEW' && $reason === self::PERIOD_ONLY_REASON;
    }

    public static function shouldShow(?string $classification, ?string $reason): bool
    {
        return in_array($classification, ['NEEDS_REVIEW', 'RETAIN'], true)
            && ! self::isPeriodOnly($classification, $reason);
    }
}
