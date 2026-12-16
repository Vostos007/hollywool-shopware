<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\ContentPanel;

use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Psr\Clock\ClockInterface;

final class ContentPanelCacheSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly ContentPanelCacheBoundaryRegistry $boundaryRegistry,
        private readonly ClockInterface $clock,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Native setResponseCache runs at -1500 and rewrites s-maxage; cap its final policy.
            KernelEvents::RESPONSE => ['onKernelResponse', -1600],
        ];
    }

    public function onKernelResponse(\Symfony\Component\HttpKernel\Event\ResponseEvent $event): void
    {
        $response = $event->getResponse();
        $context = $event->getRequest()->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);
        if (!$event->isMainRequest() || !$context instanceof SalesChannelContext) {
            return;
        }

        $boundary = $this->boundaryRegistry->nearest();
        $boundaryUnix = $event->getRequest()->attributes->get('hollywool.content_panel.cache_boundary_unix');
        if (\is_int($boundaryUnix)) {
            $fromRequest = (new \DateTimeImmutable())->setTimestamp($boundaryUnix);
            if ($boundary === null || $fromRequest < $boundary) {
                $boundary = $fromRequest;
            }
        }
        if ($boundary === null) {
            return;
        }

        $headers = $response->headers;
        // Never widen a policy: private / no-store answers (customer, cart) stay as they are.
        if ($headers->hasCacheControlDirective('private') || $headers->hasCacheControlDirective('no-store')) {
            return;
        }

        $seconds = (int) floor((float) $boundary->format('U.u') - (float) $this->clock->now()->format('U.u'));
        if ($seconds <= 0) {
            $response->setPrivate();
            $headers->addCacheControlDirective('no-store');
            foreach (['max-age', 's-maxage'] as $directive) {
                if ($headers->hasCacheControlDirective($directive)) {
                    $headers->addCacheControlDirective($directive, '0');
                }
            }

            return;
        }

        // Only shorten directives that are already there; add nothing.
        foreach (['max-age' => $seconds, 's-maxage' => $seconds, 'stale-while-revalidate' => 0, 'stale-if-error' => 0] as $directive => $cap) {
            $current = $headers->getCacheControlDirective($directive);
            if (\is_numeric($current)) {
                $headers->addCacheControlDirective($directive, (string) min((int) $current, $cap));
            }
        }
    }
}