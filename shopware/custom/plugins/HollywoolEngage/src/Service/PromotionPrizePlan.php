<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

/**
 * The prize pool for promotion doors lives in a plugin setting, one prize per line:
 * id|type|value|days, for example winter10|percent|10|14. The id is lowercase latin
 * letters, digits and underscores, up to 16 characters, unique. The type is percent
 * (a value from 1 to 100, whole or fractional) or amount (0.01 to 1000.00 in the
 * shop default currency). The days run from 1 to 90. Any invalid line or a duplicate
 * id leaves the whole pool unset. An empty field means no prizes and is no error.
 */
final class PromotionPrizePlan
{
    public const MIN_PERCENT = 1.0;
    public const MAX_PERCENT = 100.0;
    public const MIN_AMOUNT = 0.01;
    public const MAX_AMOUNT = 1000.0;
    public const MIN_DAYS = 1;
    public const MAX_DAYS = 90;

    private function __construct()
    {
    }

    /**
     * @return array<string, array{type: string, value: float, days: int}>|null prize id
     *                                                     to prize entry, null when the pool is not configured
     */
    public static function parse(string $raw): ?array
    {
        $lines = preg_split('/\R/', $raw) ?: [];
        $prizes = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $entry = self::parseLine($line);
            if ($entry === null) {
                return null;
            }
            [$id, $type, $value, $days] = $entry;
            if (isset($prizes[$id])) {
                return null;
            }
            $prizes[$id] = ['type' => $type, 'value' => $value, 'days' => $days];
        }

        return $prizes;
    }

    /**
     * @return array{0: string, 1: string, 2: float, 3: int}|null
     */
    private static function parseLine(string $line): ?array
    {
        $parts = explode('|', $line);
        if (\count($parts) !== 4) {
            return null;
        }
        [$id, $type, $valuePart, $daysPart] = $parts;
        if (!preg_match('/^[a-z0-9_]{1,16}$/', $id)) {
            return null;
        }
        if (!is_numeric($valuePart)) {
            return null;
        }
        $value = (float) $valuePart;
        if (!ctype_digit($daysPart)) {
            return null;
        }
        $days = (int) $daysPart;
        if ($days < self::MIN_DAYS || $days > self::MAX_DAYS) {
            return null;
        }
        if ($type === 'percent') {
            if ($value < self::MIN_PERCENT || $value > self::MAX_PERCENT) {
                return null;
            }

            return [$id, 'percent', $value, $days];
        }
        if ($type === 'amount') {
            if ($value < self::MIN_AMOUNT || $value > self::MAX_AMOUNT) {
                return null;
            }

            return [$id, 'amount', $value, $days];
        }

        return null;
    }
}
