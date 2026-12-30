<?php declare(strict_types=1);

namespace Hollywool\Perf\Catalog;

use Hollywool\Perf\Catalog\PromotionPreview\CatalogPromotionPreviewBuilder;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Checkout\Cart\Event\CheckoutOrderPlacedEvent;
use Shopware\Core\Checkout\Promotion\Cart\PromotionProcessor;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductStreamMappingIndexingMessage;
use Shopware\Core\Content\Product\Events\InvalidateProductCache;
use Shopware\Core\Content\ProductStream\DataAbstractionLayer\ProductStreamIndexingMessage;
use Shopware\Core\Framework\DataAbstractionLayer\Cache\EntityCacheKeyGenerator;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

// Tag even empty previews (first-promotion invalidation); cap TTL at date boundaries.
final class PromotionPreviewCacheSubscriber implements EventSubscriberInterface
{
    final public const CACHE_TAG = 'hw-promo-preview';

    public static function getSubscribedEvents(): array
    {
        return [
            // Native setResponseCache runs at -1500; cap its final policy.
            KernelEvents::RESPONSE => ['onKernelResponse', -1600],
            EntityWrittenContainerEvent::class => 'onEntityWritten',
            CheckoutOrderPlacedEvent::class => 'onOrderPlaced',
            // Native stream indexing refreshes product streamIds asynchronously;
            // only when a rebuild finishes may the cached listing price change.
            WorkerMessageHandledEvent::class => 'onStreamIndexingHandled',
        ];
    }

    public function __construct(
        private readonly CacheInvalidator $invalidator,
        private readonly CacheTagCollector $tagCollector,
        private readonly CatalogPromotionPreviewBuilder $builder,
        private readonly \Psr\Clock\ClockInterface $clock,
        private readonly bool $softPurge = false,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function onKernelResponse(\Symfony\Component\HttpKernel\Event\ResponseEvent $event): void
    {
        $response = $event->getResponse();
        $context = $event->getRequest()->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);
        if (!$event->isMainRequest() || !$context instanceof SalesChannelContext) {
            return;
        }
        $this->tagCollector->addTag(self::CACHE_TAG);
        $now = $this->clock->now();
        $requestTime = $event->getRequest()->server->get('REQUEST_TIME_FLOAT');
        $since = \is_numeric($requestTime)
            ? \DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', (float) $requestTime))
            : false;
        $boundary = $this->builder->nearestBoundaryAfter($context, $since ?: $now);
        $response->headers->addCacheControlDirective('stale-while-revalidate', '0');
        $response->headers->addCacheControlDirective('stale-if-error', '0');
        $seconds = $boundary === null ? null : (int) floor((float) $boundary->format('U.u') - (float) $this->clock->now()->format('U.u'));
        // Native soft purge may return an invalidated entry even with stale=0.
        if ($this->softPurge || $this->builder->hasFailed() || ($boundary !== null && $seconds <= 0)) {
            $response->setMaxAge(0);
            $response->setSharedMaxAge(0);
            $response->setPrivate();
            $response->headers->addCacheControlDirective('no-store');
            return;
        }
        if ($boundary === null) {
            return;
        }
        foreach (['max-age', 's-maxage'] as $directive) {
            $current = $response->headers->getCacheControlDirective($directive);
            if (\is_numeric($current)) {
                $response->headers->addCacheControlDirective($directive, (string) min((int) $current, $seconds));
            }
        }
    }

    public function onEntityWritten(EntityWrittenContainerEvent $event): void
    {
        foreach ($event->getEvents() ?? [] as $writtenEvent) {
            $name = $writtenEvent->getEntityName();
            if ($name === 'promotion_individual_code') {
                continue; // codes are never previewed on cards
            }
            foreach (['promotion', 'rule', 'product_stream'] as $entity) {
                if ($name === $entity || str_starts_with($name, $entity . '_')) {
                    $this->builder->reset();
                    $this->invalidator->invalidate([self::CACHE_TAG], true);
                    return;
                }
            }
        }
    }

    public function onOrderPlaced(CheckoutOrderPlacedEvent $event, string $eventName, EventDispatcherInterface $dispatcher): void
    {
        // The order already exists: a cache failure must never reach the checkout.
        try {
            $this->invalidateAfterOrder($event, $dispatcher);
        } catch (\Throwable $e) {
            $this->logFailure($event, $e);
        }
    }

    /** A throwing logger must never escape into checkout either. */
    private function logFailure(CheckoutOrderPlacedEvent $event, \Throwable $e): void
    {
        try {
            $this->logger?->error('Cache invalidation after order placed failed', [
                'orderId' => $event->getOrderId(),
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        } catch (\Throwable) {
            // nothing left to do: the order is already placed
        }
    }

    private function invalidateAfterOrder(CheckoutOrderPlacedEvent $event, EventDispatcherInterface $dispatcher): void
    {
        // Each step has its own guard, so a failed global purge still refreshes the sold goods.
        $lines = null;
        try {
            $lines = $event->getOrder()->getLineItems();
        } catch (\Throwable $e) {
            $this->logFailure($event, $e);
        }
        try {
            if ($lines === null || $this->usesUpLimitedPromotion($lines)) {
                $this->builder->reset();
                $this->invalidator->invalidate([self::CACHE_TAG], true);
            }
        } catch (\Throwable $e) {
            $this->logFailure($event, $e);
        }
        try {
            // Core lowers the stock by SQL and leaves the pages cached: refresh the sold goods and their listings.
            $ids = [];
            foreach ($lines ?? [] as $line) {
                if ($line->getProductId() !== null) {
                    $ids[$line->getProductId()] = true;
                }
            }
            if ($ids === []) {
                return;
            }
            $ids = array_map('strval', array_keys($ids));
        } catch (\Throwable $e) {
            $this->logFailure($event, $e);
            return;
        }
        try {
            $dispatcher->dispatch(new InvalidateProductCache($ids, true));
        } catch (\Throwable $e) {
            $this->logFailure($event, $e);
        }
        try {
            // Hand-picked blocks and add-on choices carry the variant's own tag, the core event clears only the parent's;
            // a failing dispatcher above never skips this.
            $this->invalidator->invalidate(array_map(EntityCacheKeyGenerator::buildProductTag(...), $ids), true);
        } catch (\Throwable $e) {
            $this->logFailure($event, $e);
        }
    }

    /** An order changes the prices of other goods only by using up a limited automatic promotion; codes are never previewed. */
    private function usesUpLimitedPromotion(iterable $lines): bool
    {
        foreach ($lines as $line) {
            $payload = $line->getPayload() ?? [];
            if ($line->getType() === PromotionProcessor::LINE_ITEM_TYPE
                && ($payload['code'] ?? '') === '' && ($payload['limitedRedemptions'] ?? true)) {
                return true;
            }
        }
        return false;
    }

    public function onStreamIndexingHandled(WorkerMessageHandledEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if (!$message instanceof ProductStreamIndexingMessage && !$message instanceof ProductStreamMappingIndexingMessage) {
            return;
        }
        $this->builder->reset();
        $this->invalidator->invalidate([self::CACHE_TAG], true);
    }
}
