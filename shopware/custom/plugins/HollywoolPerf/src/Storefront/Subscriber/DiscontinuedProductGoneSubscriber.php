<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Framework\Routing\RequestTransformer;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Answer 410 Gone - not 404 - for product URLs we deliberately retired.
 *
 * Removing a product from the catalogue leaves its SEO URLs indexed and
 * crawled for months. A 404 reads to a crawler as "maybe temporary, come
 * back"; a 410 is the explicit "this is gone, drop it" signal, and it is what
 * NAVIGATION_MAP section "Stock-Zero and Discontinued-Product URL Behaviour"
 * specifies. Shopware 6.7 has no native path for this.
 *
 * Deliberately conservative: 410 is only sent when the product behind the URL
 * is provably gone - the row is deleted, or it is `active = 0`. An ACTIVE
 * product that 404s is a bug on our side (a parent with no sellable variant,
 * or a mainVariantId pinned to an inactive variant - see
 * repair zero active variant parents), and tombstoning it would
 * tell Google to permanently drop a page we are about to fix. Those keep
 * their 404 on purpose.
 */
class DiscontinuedProductGoneSubscriber implements EventSubscriberInterface
{
    private const PRODUCT_ROUTE = 'frontend.detail.page';

    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // after Shopware has produced the error response, before SeoRobotsSubscriber (-1000)
        return [
            KernelEvents::RESPONSE => ['markRetiredProductUrlsAsGone', -900],
        ];
    }

    public function markRetiredProductUrlsAsGone(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $response = $event->getResponse();
        $request = $event->getRequest();

        // The storefront error renderer (NotFoundSubscriber::renderErrorPage)
        // duplicates the failing request, adds the 'exception' attribute and
        // handles it with the MAIN_REQUEST flag. Converting THAT copy to 410
        // caches the 410 as the whole domain+language not-found bucket entry
        // (error-page-<sc><domain><language>), so afterwards EVERY unknown
        // path of the locale answers 410 until the pool TTL expires — the
        // /de/Impressum 410 of backlog 72e1e9bc was this bucket, not the page.
        // Same discipline as SeoCrossLocaleRedirectSubscriber: skip the error
        // render; the outer main request still converts per-path afterwards.
        if ($request->attributes->has('exception')) {
            return;
        }

        // A retired product reached via the /detail/{productId} service route
        // still answers 200 with a working buy button: Shopware resolves it by
        // id and skips the availability check the seo-url path applies. No link
        // or sitemap points there, but it is still buyable. Answer the same as a
        // retired seo url - 410, no body - so a removed product is never
        // purchasable, even by id. (A live product on this route stays 200:
        // productIsRetired returns false and we fall through.)
        if ($response->getStatusCode() === Response::HTTP_OK
            && $request->attributes->get('_route') === self::PRODUCT_ROUTE) {
            $productId = $request->attributes->get('productId');
            if (\is_string($productId) && $productId !== '') {
                $productId = strtolower(str_replace('-', '', $productId));
                if ($this->productIsRetired($productId)) {
                    $response->setStatusCode(Response::HTTP_GONE);
                    $response->setContent('');
                    $response->headers->remove('Content-Length');
                    $this->logger->info('hollywool.gone.retired_product_detail_route', [
                        'productId' => $productId,
                    ]);

                    return;
                }
            }
        }

        if ($response->getStatusCode() !== Response::HTTP_NOT_FOUND) {
            return;
        }

        $request = $event->getRequest();
        $path = $this->resolvedSeoPath($request);
        if ($path === null) {
            return;
        }

        $salesChannelId = $this->salesChannelId($request);
        if ($salesChannelId === null) {
            return;
        }

        $productId = $this->productIdForSeoPath($path, $salesChannelId);
        if ($productId === null) {
            // never was a product URL of ours - leave the 404 alone
            return;
        }

        if (!$this->productIsRetired($productId)) {
            // active product that still 404s: our bug, not a retirement.
            // Keep 404 so the page can come back without an indexing penalty.
            $this->logger->info('hollywool.gone.skipped_active_product', [
                'path' => $path,
                'productId' => $productId,
            ]);

            return;
        }

        $response->setStatusCode(Response::HTTP_GONE);
        $this->logger->info('hollywool.gone.retired_product_url', [
            'path' => $path,
            'productId' => $productId,
        ]);
    }

    /**
     * Path with the sales-channel domain prefix (/de, /ru) already stripped,
     * which is the form stored in seo_url.seo_path_info.
     */
    private function resolvedSeoPath(Request $request): ?string
    {
        $resolved = $request->attributes->get(RequestTransformer::SALES_CHANNEL_RESOLVED_URI);
        if (!\is_string($resolved) || $resolved === '') {
            return null;
        }

        $path = ltrim($resolved, '/');

        return $path === '' ? null : $path;
    }

    private function salesChannelId(Request $request): ?string
    {
        $context = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);
        if ($context instanceof SalesChannelContext) {
            return $context->getSalesChannelId();
        }

        $id = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID);

        return \is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * Any seo_url row - including is_deleted = 1 - proves the path once served
     * this product, which is exactly the population whose links are still out
     * there being crawled.
     */
    private function productIdForSeoPath(string $path, string $salesChannelId): ?string
    {
        $id = $this->connection->fetchOne(
            'SELECT LOWER(HEX(foreign_key))
               FROM seo_url
              WHERE seo_path_info = :path
                AND route_name = :route
                AND (sales_channel_id = UNHEX(:salesChannelId) OR sales_channel_id IS NULL)
              LIMIT 1',
            [
                'path' => $path,
                'route' => self::PRODUCT_ROUTE,
                'salesChannelId' => $salesChannelId,
            ],
        );

        return \is_string($id) && $id !== '' ? $id : null;
    }

    private function productIsRetired(string $productId): bool
    {
        $active = $this->connection->fetchOne(
            'SELECT active FROM product WHERE id = UNHEX(:id) AND version_id = UNHEX("0fa91ce3e96a4bc2be4bd9ce752c3425") LIMIT 1',
            ['id' => $productId],
        );

        // false = no row at all: the product was deleted outright
        if ($active === false || $active === null) {
            return true;
        }

        return (int) $active === 0;
    }
}
