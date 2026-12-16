<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Twig;

use Hollywool\Perf\Storefront\StructuredData\VariantColorLabel;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class JsonLdTwigExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('hollywool_variant_color_label', [$this, 'variantColorLabel']),
        ];
    }

    public function variantColorLabel(?string $optionName, ?string $variantProductName): string
    {
        return VariantColorLabel::resolve($optionName ?? '', $variantProductName ?? '');
    }
}
