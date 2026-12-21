<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

/**
 * The manual task plan lives in a plugin setting, one task per line:
 * key|button|value|points|title en|title de|title fr|title ru. The button is
 * link, window or copy. Field edge whitespace is trimmed. Any invalid line (a
 * key outside the rule or equal to a catalog type, an unknown button, a value
 * outside its rule, points or a title outside the limits) or a duplicate key
 * leaves the whole plan unset; an empty setting answers an empty list.
 */
final class ManualTaskPlan
{
    private const MAX_POINTS = 2147483647;
    private const MAX_VALUE = 500;
    private const MAX_TEXT = 120;
    private const BUTTONS = ['link', 'window', 'copy'];

    public function __construct(private readonly EngageConfig $config)
    {
    }

    /**
     * The manual tasks of one sales channel, in line order; an empty list when
     * the plan is empty or not configured.
     *
     * @return list<array{key: string, button: string, value: string, points: int, titles: array<string, string>}>
     */
    public function tasks(?string $salesChannelId): array
    {
        return self::parse($this->config->tasksManual($salesChannelId)) ?? [];
    }

    /**
     * @return list<array{key: string, button: string, value: string, points: int, titles: array<string, string>}>|null
     *                                                     null when the plan is not configured
     */
    public static function parse(string $raw): ?array
    {
        $lines = preg_split('/\R/', $raw) ?: [];
        $tasks = [];
        $seen = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $task = self::parseLine($line);
            if ($task === null) {
                return null;
            }
            if (isset($seen[$task['key']])) {
                return null;
            }
            $seen[$task['key']] = true;
            $tasks[] = $task;
        }

        return $tasks;
    }

    /**
     * @return array{key: string, button: string, value: string, points: int, titles: array<string, string>}|null
     */
    private static function parseLine(string $line): ?array
    {
        $fields = explode('|', $line);
        if (\count($fields) !== 8) {
            return null;
        }
        $fields = array_map(static fn (string $field): string => trim($field), $fields);
        [$key, $button, $value, $points, $titleEn, $titleDe, $titleFr, $titleRu] = $fields;
        if (preg_match('/^[a-z0-9_]{1,32}\z/', $key) !== 1 || \in_array($key, TaskCatalog::KEYS, true)) {
            return null;
        }
        if (!\in_array($button, self::BUTTONS, true)) {
            return null;
        }
        if ($button === 'copy') {
            if (mb_strlen($value) < 1 || mb_strlen($value) > self::MAX_TEXT) {
                return null;
            }
        } elseif (!self::addressOk($value)) {
            return null;
        }
        if (!ctype_digit($points)) {
            return null;
        }
        $points = (int) $points;
        if ($points < 1 || $points > self::MAX_POINTS) {
            return null;
        }
        $titles = ['en' => $titleEn, 'de' => $titleDe, 'fr' => $titleFr, 'ru' => $titleRu];
        if ($titles['en'] === '' || mb_strlen($titles['en']) > self::MAX_TEXT) {
            return null;
        }
        foreach (['de', 'fr', 'ru'] as $code) {
            if (mb_strlen($titles[$code]) > self::MAX_TEXT) {
                return null;
            }
        }

        return ['key' => $key, 'button' => $button, 'value' => $value, 'points' => $points, 'titles' => $titles];
    }

    /** link and window take an https or local address without spaces or quotes. */
    private static function addressOk(string $value): bool
    {
        if ($value === '' || mb_strlen($value) > self::MAX_VALUE) {
            return false;
        }
        if (preg_match('/[\s\'"]/', $value) === 1) {
            return false;
        }

        return str_starts_with($value, 'https://') || str_starts_with($value, '/');
    }
}
