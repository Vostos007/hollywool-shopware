<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * Sizes of a draft from the --size options ("key=Label"). The result is a list, not a map keyed
 * by the size: PHP turns a numeric array key such as "38" into an int, and the recipe key
 * builder takes a string. A size given twice keeps its first place and the last label.
 */
final class DraftSizes
{
    /**
     * @param array<array-key, mixed> $specs
     *
     * @return list<array{key: string, label: string}>|null null when a key is not valid
     */
    public static function parse(array $specs): ?array
    {
        $sizes = [];
        foreach ($specs ?: ['draft=Draft'] as $spec) {
            [$key, $label] = array_pad(explode('=', (string) $spec, 2), 2, '');
            if (!preg_match('/^[a-z0-9][a-z0-9\-]{0,31}$/', $key)) {
                return null;
            }
            $entry = ['key' => $key, 'label' => $label !== '' ? $label : $key];
            $found = false;
            foreach ($sizes as $i => $known) {
                if ($known['key'] === $key) {
                    $sizes[$i] = $entry;
                    $found = true;
                }
            }
            if (!$found) {
                $sizes[] = $entry;
            }
        }

        return $sizes;
    }
}
