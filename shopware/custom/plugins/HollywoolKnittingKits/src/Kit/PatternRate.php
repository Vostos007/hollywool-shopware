<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * The form names the points-per-EUR rate its points were priced at. When that is not the shop's current
 * rate, the request is answered with a message (409) and the page is shown again; nothing is spent.
 * A request without the field is accepted only while the shop runs at the old rate of 100.
 */
final class PatternRate
{
    /** The rate of forms from before the field existed, assumed for a request that does not name one. */
    public const LEGACY_RATE = 100;

    /** @return int|null the rate named by the form, null when it is absent or not a plain positive integer */
    public static function posted(mixed $value): ?int
    {
        return \is_string($value) && ctype_digit($value) && $value !== '' && (int) $value > 0 ? (int) $value : null;
    }

    /** True when points are being used and the form's rate differs from the current one. */
    public static function changed(int $points, ?int $postedRate, ?int $currentRate, bool $fieldSent): bool
    {
        if ($points <= 0 || $currentRate === null) {
            return false;
        }
        if ($fieldSent && $postedRate === null) {
            return true;   // a field that is present but garbage never passes
        }

        if (!$fieldSent) {
            return $currentRate !== self::LEGACY_RATE;
        }

        return $postedRate !== $currentRate;
    }

    /**
     * Changing the points of a selection that was made at another rate: the old number of points is never
     * carried over, so the request must name today's rate (a choice made on the page shown at today's rate).
     * Paying without points is always allowed.
     */
    public static function editRefused(int $points, bool $selectionIsCurrent, ?int $postedRate, ?int $currentRate): bool
    {
        return $points > 0 && $currentRate !== null && !$selectionIsCurrent && $postedRate !== $currentRate;
    }
}
