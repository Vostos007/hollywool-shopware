<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\YarnSubstitute;

/** Search titles are independent of the visible guide heading. */
final class YarnGuideMetaTitle
{
    /** @param callable(string, array<string, string>): string $translate */
    public static function select(string $yarnName, callable $translate): string
    {
        $params = ['%yarn%' => $yarnName];
        $key = 'hollywool.guide.substitutesMetaTitle';
        $title = $translate($key, $params);
        if ($title !== $key) {
            if (mb_strlen($title) <= 60) {
                return $title;
            }

            $shortKey = 'hollywool.guide.substitutesMetaTitleShort';
            $short = $translate($shortKey, $params);
            if ($short !== $shortKey) {
                // Keep the complete yarn name even when dropping the brand is not enough.
                return mb_strlen($short) > 60 && str_ends_with($short, ' | Hollywool')
                    ? rtrim(substr($short, 0, -strlen(' | Hollywool')))
                    : $short;
            }
        }

        return $translate('hollywool.guide.substitutesTitle', $params);
    }
}
