<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Twig;

use Hollywool\Perf\Storefront\StructuredData\GtinProperty;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class GtinTwigExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('hollywool_gtin', [$this, 'gtin']),
        ];
    }

    /**
     * @return array<string, string>|null
     */
    public function gtin(?string $ean): ?array
    {
        return GtinProperty::fromEan($ean);
    }
}
