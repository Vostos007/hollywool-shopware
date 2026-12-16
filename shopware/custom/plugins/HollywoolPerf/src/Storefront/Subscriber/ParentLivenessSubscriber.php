<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Storefront\Page\Product\ProductPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Backlog a3ea2ce7 (draft): a live VARIANT must not canonicalize onto a dead
 * parent. The PDP meta template canonicalizes every variant to its parent
 * (page.product.parentId), but nothing guarantees the parent row is still
 * alive: when a parent is retired while its children stay active, every child
 * page prints <link rel="canonical" href="/detail/<parent-uuid>">, a raw 404
 * address, and drops out of the index (39 live pages on 08.10).
 *
 * This subscriber exposes parent and canonical-product liveness as an
 * extension. It deliberately does not synthesize a partial parent entity:
 * PDP rendering can need fields and associations not present in that probe.
 * Families with a live target keep consolidation; a dead target falls back
 * to the child URL.
 */
class ParentLivenessSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ProductPageLoadedEvent::class => 'exposeParentLiveness',
        ];
    }

    public function exposeParentLiveness(ProductPageLoadedEvent $event): void
    {
        $product = $event->getPage()->getProduct();
        $parentId = $product->getParentId();
        $canonicalProductId = $product->getCanonicalProductId();
        if ($parentId === null && $canonicalProductId === null) {
            return;
        }

        $parentActive = $parentId === null ? null : $this->isProductActive($parentId);
        $canonicalProductActive = $canonicalProductId === null
            ? null
            : ($canonicalProductId === $parentId
                ? $parentActive
                : $this->isProductActive($canonicalProductId));

        $product->addExtension('hollywoolParentLiveness', new ArrayEntity([
            // A missing row is as dead as an inactive product.
            'parentActive' => $parentActive,
            'canonicalProductActive' => $canonicalProductActive,
        ]));
    }

    private function isProductActive(string $productId): bool
    {
        $active = $this->connection->fetchOne(
            'SELECT active FROM product WHERE id = :id AND version_id = :versionId',
            [
                'id' => Uuid::fromHexToBytes($productId),
                'versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            ],
            [
                'id' => ParameterType::BINARY,
                'versionId' => ParameterType::BINARY,
            ],
        );

        return (int) $active === 1;
    }
}
