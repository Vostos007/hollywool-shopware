<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Twig;

use Hollywool\Perf\Storefront\ContentPanel\ContentPanelNavigableUrl;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

final class ContentPanelTwigExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('hw_navigable_href', [ContentPanelNavigableUrl::class, 'accept']),
        ];
    }
}