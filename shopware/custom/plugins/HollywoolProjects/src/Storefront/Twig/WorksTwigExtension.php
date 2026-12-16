<?php declare(strict_types=1);

namespace Hollywool\Projects\Storefront\Twig;

use Hollywool\Projects\Service\ProjectsConfig;
use Hollywool\Projects\Service\ProjectStore;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class WorksTwigExtension extends AbstractExtension
{
    /** A text link to the gallery appears in the footer only once there is more than one example (COMMUNITY-NAVIGATION-UX). */
    public const MIN_WORKS_FOR_LINK = 3;

    private ?bool $linkVisible = null;

    public function __construct(private readonly ProjectsConfig $config, private readonly ProjectStore $store)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('hw_projects_private', fn (SalesChannelContext $c): bool => $this->config->privateProjects($c->getSalesChannelId())),
            new TwigFunction('hw_projects_gallery', fn (SalesChannelContext $c): bool => $this->config->publicGallery($c->getSalesChannelId())),
            new TwigFunction('hw_works_link_visible', fn (SalesChannelContext $c): bool => $this->linkVisible($c)),
            new TwigFunction('hw_works_for_pattern', fn (SalesChannelContext $c, ?string $productId, int $limit = 1): ?array => $this->forPattern($c, $productId, $limit)),
        ];
    }

    /**
     * "Works on this pattern" for a page that is not the product page (the kit page): the same
     * approved works ProductWorksSubscriber shows, or null when the gallery is off or there is none,
     * so the page renders no empty block.
     *
     * @return array{items: list<array<string,mixed>>, total: int, productId: string, canWrite: bool}|null
     */
    private function forPattern(SalesChannelContext $context, ?string $productId, int $limit): ?array
    {
        $channel = $context->getSalesChannelId();
        if ($productId === null || !Uuid::isValid($productId) || !$this->config->publicGallery($channel)) {
            return null;
        }
        $total = $this->store->countForProduct($channel, $productId);
        if ($total === 0) {
            return null;
        }

        return [
            'items' => $this->store->forProduct($channel, $productId, max(1, min(3, $limit))),
            'total' => $total,
            'productId' => $productId,
            'canWrite' => $this->config->privateProjects($channel),
        ];
    }

    private function linkVisible(SalesChannelContext $context): bool
    {
        return $this->linkVisible ??= $this->config->publicGallery($context->getSalesChannelId())
            && $this->store->publishedCount($context->getSalesChannelId()) >= self::MIN_WORKS_FOR_LINK;
    }
}
