<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

/**
 * The wheel sectors live in a plugin setting, one sector per line:
 * key|weight|prize|title en|title de|title fr|title ru, for example
 * fifteen|20|points:15|15 points|15 Punkte|15 points|15 points. The key is lowercase
 * latin letters, digits and underscores, up to 16 characters, unique. The weight is
 * a whole number from 1 to 1000. The prize is none, points:N (1 to 10000),
 * promotion:<id> (the pool check happens in the service), code:<32 hex characters>
 * or physical:<label> with a label of lowercase latin letters, digits and
 * underscores, up to 24 characters. The English title carries 1 to 120 characters,
 * the other three may be empty and fall back to the English one. Line edge
 * whitespace is trimmed, empty lines are skipped. Any invalid entry, a duplicate key,
 * fewer than 2 or more than 24 sectors leave the whole plan unset. An empty field
 * means no sectors and is no error.
 */
final class WheelPlan
{
    public const MIN_SECTORS = 2;
    public const MAX_SECTORS = 24;
    public const MIN_WEIGHT = 1;
    public const MAX_WEIGHT = 1000;
    public const MIN_POINTS = 1;
    public const MAX_POINTS = 10000;
    public const MAX_TITLE = 120;
    public const MAX_LABEL = 24;

    private function __construct()
    {
    }

    /**
     * @return list<array<string, mixed>>|null the sectors in line order,
     *                                              null when the plan is not configured
     */
    public static function parse(string $raw): ?array
    {
        $lines = preg_split('/\R/', $raw) ?: [];
        $sectors = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $sector = self::parseLine($line);
            if ($sector === null) {
                return null;
            }
            if (\in_array($sector['key'], array_column($sectors, 'key'), true)) {
                return null;
            }
            $sectors[] = $sector;
        }
        if ($sectors === []) {
            return [];
        }
        if (\count($sectors) < self::MIN_SECTORS || \count($sectors) > self::MAX_SECTORS) {
            return null;
        }

        return $sectors;
    }

    /**
     * @param list<array<string, mixed>>|null $sectors
     * @param array<string, array<string, mixed>>|null $prizes
     */
    public static function isConfigured(string $pickKey, ?array $sectors, ?array $prizes): bool
    {
        if ($pickKey === '' || $sectors === null || \count($sectors) < self::MIN_SECTORS) {
            return false;
        }
        foreach ($sectors as $sector) {
            if ($sector['prize']['type'] === 'promotion' && !isset($prizes[$sector['prize']['promotionId']])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function parseLine(string $line): ?array
    {
        $parts = explode('|', $line);
        if (\count($parts) !== 7) {
            return null;
        }
        [$key, $weightPart, $prizePart, $titleEn, $titleDe, $titleFr, $titleRu] = $parts;
        if (!preg_match('/^[a-z0-9_]{1,16}$/', $key)) {
            return null;
        }
        if (!ctype_digit($weightPart)) {
            return null;
        }
        $weight = (int) $weightPart;
        if ($weight < self::MIN_WEIGHT || $weight > self::MAX_WEIGHT) {
            return null;
        }
        $titleEn = trim($titleEn);
        if ($titleEn === '' || mb_strlen($titleEn) > self::MAX_TITLE) {
            return null;
        }
        $prize = self::parsePrize(trim($prizePart));
        if ($prize === null) {
            return null;
        }

        return [
            'key' => $key,
            'weight' => $weight,
            'titles' => [
                'en' => $titleEn,
                'de' => trim($titleDe),
                'fr' => trim($titleFr),
                'ru' => trim($titleRu),
            ],
            'prize' => $prize,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function parsePrize(string $raw): ?array
    {
        if ($raw === 'none') {
            return ['type' => 'none'];
        }
        $parts = explode(':', $raw);
        if (\count($parts) !== 2) {
            return null;
        }
        [$kind, $value] = $parts;
        if ($kind === 'points') {
            if (!ctype_digit($value)) {
                return null;
            }
            $points = (int) $value;
            if ($points < self::MIN_POINTS || $points > self::MAX_POINTS) {
                return null;
            }

            return ['type' => 'points', 'value' => $points];
        }
        if ($kind === 'promotion') {
            if (!preg_match('/^[a-z0-9_]{1,16}$/', $value)) {
                return null;
            }

            return ['type' => 'promotion', 'promotionId' => $value];
        }
        if ($kind === 'code') {
            if (!preg_match('/^[0-9a-f]{32}$/', $value)) {
                return null;
            }

            return ['type' => 'code', 'promotionId' => $value];
        }
        if ($kind === 'physical') {
            if (!preg_match('/^[a-z0-9_]{1,' . self::MAX_LABEL . '}$/', $value)) {
                return null;
            }

            return ['type' => 'physical', 'label' => $value];
        }

        return null;
    }
}
