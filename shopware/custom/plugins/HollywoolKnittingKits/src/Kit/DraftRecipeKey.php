<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * recipe_key of a draft, 64 characters at most. A short key stays readable
 * (draft-<pattern>-<sha8>-<size>). A key that does not fit is not cut, because cutting made two
 * sizes of a long pattern key equal and INSERT IGNORE then dropped the second size: it is
 * a hash of the whole triple instead.
 */
final class DraftRecipeKey
{
    private const MAX = 64;

    public static function make(string $patternKey, string $sha256, string $sizeKey): string
    {
        $readable = 'draft-' . $patternKey . '-' . substr($sha256, 0, 8) . '-' . $sizeKey;
        if (\strlen($readable) <= self::MAX) {
            return $readable;
        }

        return 'draft-' . substr(hash('sha256', $patternKey . "\0" . $sha256 . "\0" . $sizeKey), 0, 40);
    }
}
