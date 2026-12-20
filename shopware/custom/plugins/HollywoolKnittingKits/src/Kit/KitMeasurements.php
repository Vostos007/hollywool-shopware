<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * Body chest and finished garment width per size (Resources/kit-measurements/<pattern
 * key>.json, written by scripts/kit_schematics/build_kit_measurements.py from the pattern
 * PDF tables). The kit page shows both so a buyer can pick by body chest or by the flat
 * width of a sweater they own; a kit without a file keeps the finished-girth labels of
 * its recipe. Source of truth is the pattern table, never a guess from the label.
 */
final class KitMeasurements
{
    private const KEY = '[a-z0-9]+(?:-[a-z0-9]+)*';

    private readonly string $directory;

    public function __construct(?string $directory = null)
    {
        $this->directory = $directory ?? \dirname(__DIR__) . '/Resources/kit-measurements';
    }

    /**
     * The size rows of a kit, or null when it has no measurements file.
     *
     * @return list<array{label: string, body: array{int, int}, width: array{int, int}}>|null
     */
    public function sizes(?string $patternKey): ?array
    {
        if ($patternKey === null || !preg_match('/^' . self::KEY . '\z/', $patternKey)) {
            return null;
        }
        $raw = @file_get_contents($this->directory . '/' . $patternKey . '.json');
        $data = \is_string($raw) ? json_decode($raw, true) : null;
        if (!\is_array($data) || !\is_array($data['sizes'] ?? null)) {
            return null;
        }
        $rows = [];
        foreach ($data['sizes'] as $row) {
            if (!\is_array($row) || !\is_string($row['label'] ?? null) || trim($row['label']) === '') {
                continue;
            }
            $body = self::range($row['body'] ?? null);
            $width = self::range($row['width'] ?? null);
            if ($body === null || $width === null) {
                continue;
            }
            $rows[] = ['label' => trim($row['label']), 'body' => $body, 'width' => $width];
        }

        return $rows === [] ? null : $rows;
    }

    /**
     * A [min, max] centimetre pair from a pair or a single number; null when not a sane range.
     *
     * @return array{int, int}|null
     */
    private static function range(mixed $value): ?array
    {
        $values = \is_array($value) ? array_values($value) : [$value];
        if (\count($values) < 1 || \count($values) > 2) {
            return null;
        }
        $numbers = [];
        foreach ($values as $entry) {
            if (!is_numeric($entry)) {
                return null;
            }
            $numbers[] = (int) round((float) $entry);
        }
        $min = min($numbers);
        $max = max($numbers);

        return ($min > 0 && $max < 400) ? [$min, $max] : null;
    }
}
