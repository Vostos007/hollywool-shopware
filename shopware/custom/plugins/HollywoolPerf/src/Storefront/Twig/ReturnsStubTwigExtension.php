<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Stand-in for ReturnsTwigExtension in the public repository export, which ships the
 * storefront templates but not the returns module: the same three Twig functions, nothing
 * behind them. The private build never registers it; returns.xml already declares the same
 * function names there.
 */
final class ReturnsStubTwigExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('hw_returns_available', [$this, 'available']),
            new TwigFunction('hw_returns_statuses', [$this, 'statuses']),
            new TwigFunction('hw_returns_physical', [$this, 'physical']),
        ];
    }

    public function available(?string $customerEmail = null): bool
    {
        return false;
    }

    /** @return list<array<string,mixed>> */
    public function statuses(string $orderId): array
    {
        return [];
    }

    public function physical(string $orderId): bool
    {
        return false;
    }
}
