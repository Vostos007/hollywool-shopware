<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

/**
 * The door plan lives in a plugin setting, one door per line: day:type[:value].
 * Types: none (a door without a prize), points (a points prize) and promotion
 * (a personal promotion prize, day:promotion:<id> where the id names a prize in
 * the plugin's prize pool). Line edge whitespace is trimmed, empty lines are
 * skipped. Any invalid entry (day outside 1 to 24, unknown type, points outside
 * 1 to 2147483647, a promotion id outside the prize id shape, a duplicate day, an
 * empty field) leaves the whole plan unset.
 */
final class CalendarPlan
{
    private const TYPES = ['none', 'points', 'promotion'];
    private const MIN_POINTS = 1;
    private const MAX_POINTS = 2147483647;

    private function __construct()
    {
    }

    /**
     * @return array<int, array{type: string, value: int, promotionId?: string}>|null day number
     *                                                     to prize entry, null when the plan is not configured
     */
    public static function parse(string $raw): ?array
    {
        $lines = preg_split('/\R/', $raw) ?: [];
        $plan = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $entry = self::parseLine($line);
            if ($entry === null) {
                return null;
            }
            $day = $entry[0];
            $type = $entry[1];
            if (isset($plan[$day])) {
                return null;
            }
            $plan[$day] = $type === 'promotion'
                ? ['type' => $type, 'value' => 0, 'promotionId' => $entry[3]]
                : ['type' => $type, 'value' => $entry[2]];
        }

        return $plan === [] ? null : $plan;
    }

    /**
     * @return array{0: int, 1: string, 2: int, 3?: string}|null
     */
    private static function parseLine(string $line): ?array
    {
        $parts = explode(':', $line);
        if (\count($parts) < 2 || \count($parts) > 3) {
            return null;
        }
        $dayPart = $parts[0];
        $type = $parts[1];
        $valuePart = $parts[2] ?? null;
        if (!ctype_digit($dayPart)) {
            return null;
        }
        $day = (int) $dayPart;
        if ($day < 1 || $day > 24) {
            return null;
        }
        if (!\in_array($type, self::TYPES, true)) {
            return null;
        }
        if ($type === 'none') {
            return $valuePart === null ? [$day, 'none', 0] : null;
        }
        if ($type === 'promotion') {
            if ($valuePart === null || !preg_match('/^[a-z0-9_]{1,16}$/', $valuePart)) {
                return null;
            }

            return [$day, 'promotion', 0, $valuePart];
        }
        if ($valuePart === null || !ctype_digit($valuePart)) {
            return null;
        }
        $value = (int) $valuePart;
        if ($value < self::MIN_POINTS || $value > self::MAX_POINTS) {
            return null;
        }

        return [$day, 'points', $value];
    }
}
