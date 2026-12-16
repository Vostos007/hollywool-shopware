<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront;

use Shopware\Storefront\Theme\AbstractCompilerConfiguration;
use Shopware\Storefront\Theme\AbstractScssCompiler;

final class FlagCssCompiler extends AbstractScssCompiler
{
    private const FLAGS = [
        'gb' => '825310f9bcc8892559317bfc87fc28d5d7bad06c02d562b5740aafcf4b040803',
        'us' => 'c70ba1cb67cc649da2b1f5dc4a26891437d8bba2cc098c88461e6bfc23949d9e',
    ];

    private const FLAG_RULE = '~(?:^|(?<=}))(\.language-flag\.country-(gb|us)\{background-image:url\(")data:image/svg\+xml;base64,([A-Za-z0-9+/=]+)("\)\})~';

    public function __construct(private readonly AbstractScssCompiler $inner)
    {
    }

    public function compileString(
        AbstractCompilerConfiguration $config,
        string $scss,
        ?string $path = null
    ): string {
        $css = $this->inner->compileString($config, $scss, $path);
        // The decorator is already installed when the visual broker recompiles a
        // rollback. Preserve the stable HollywoolTheme bundle without V109 styles.
        if (!str_contains($css, '--hollywool-theme: "HollywoolTheme"') || !str_contains($css, '.hwt-frame{')) {
            return $css;
        }

        // Shopware 6.7.12.1 embeds these exact SVGs as base64. Percent-encoding the
        // same bytes compresses better without changing which image the browser decodes.
        if (preg_match_all(self::FLAG_RULE, $css, $matches, PREG_SET_ORDER) !== count(self::FLAGS)) {
            return $css;
        }

        $replacements = [];
        $seen = [];
        foreach ($matches as [$rule, $prefix, $country, $base64, $suffix]) {
            $svg = base64_decode($base64, true);
            if (isset($seen[$country]) || $svg === false || hash('sha256', $svg) !== self::FLAGS[$country]) {
                return $css;
            }

            $seen[$country] = true;
            // These URI characters are safe inside a double-quoted CSS url().
            $encoded = strtr(rawurlencode($svg), [
                '%24' => '$', '%27' => "'", '%2C' => ',', '%2F' => '/', '%3A' => ':',
                '%3B' => ';', '%3D' => '=', '%40' => '@',
            ]);
            $replacements[$rule] = $prefix . 'data:image/svg+xml,' . $encoded . $suffix;
        }

        return preg_replace_callback(
            self::FLAG_RULE,
            static fn (array $match): string => $replacements[$match[0]],
            $css
        ) ?? $css;
    }
}
