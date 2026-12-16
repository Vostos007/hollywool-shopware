<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Controller;

use Hollywool\Perf\Service\TransientDestinationQuoteService;
use Hollywool\Perf\Storefront\GeoIp\SalesCountryLookup;
use Hollywool\Perf\Storefront\GeoIp\ShippingCountryChoice;
use Hollywool\Perf\Storefront\GeoIp\VisitorCountrySource;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Destination-correct shipping quote for the PDP, outside the shared HTML
 * cache. Pages render with the sales-channel default country; this endpoint
 * answers, for a guest, what the estimate would be for the country the visitor
 * is actually connecting from.
 *
 * Hierarchy, deliberately one-directional: a logged-in customer's estimate
 * follows their address, and a country the visitor explicitly chose (persisted
 * via the native checkout form) was chosen on purpose — in both cases the
 * server-rendered estimate already wins and this endpoint says so instead of
 * computing anything. Only the GeoIP reader's own resolution of the connection
 * address may steer the preview, and only onto a country the native country
 * route returns: active and allowed for this sales channel. No country is ever
 * read from the request; an unknown or unsupported destination degrades to an
 * explicit "unknown" state so the storefront can show its honest fallback
 * instead of silently keeping a German quote.
 *
 * Nothing is written: the quote is computed by TransientDestinationQuoteService
 * against a per-request context, and the answer is advisory until a real
 * checkout address exists.
 *
 * Review round 3, finding 1 (07.12): the cached card shows the default
 * country's numbers, and the automatic delivery country may switch the
 * context while the card is open. Every guest answer therefore carries a
 * whole tariff of ONE country — name, price, tiers and the scale's ladder and
 * weight bands, all from one transient context — so the card can redraw its
 * visible scale from one answer, whichever answer arrives:
 * - "persisted": the context country differs from the default, or the buyer
 *   submitted the country (ShippingCountryChoice, also when it is the
 *   default). The quote is that country's; the visitor's origin is not read.
 * - "quote": the context still has the default country by default; the
 *   visitor's country source (GeoIP in the shop, a fixed source on a stand)
 *   steers the preview.
 * - "unknown": no such country, or not one this sales channel sells to.
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID]])]
final class ShippingQuoteController extends StorefrontController
{
    private const PRODUCT_ID_PATTERN = '/^[0-9a-f]{32}$/i';

    public function __construct(
        private readonly VisitorCountrySource $countrySource,
        private readonly SalesCountryLookup $salesCountries,
        private readonly SalesChannelRepository $productRepository,
        private readonly TransientDestinationQuoteService $quoteService,
        private readonly RateLimiterFactory $rateLimiter,
        private readonly string $kernelSecret,
    ) {
    }

    #[Route(
        path: '/hollywool/shipping-quote',
        name: 'frontend.hollywool.shipping_quote',
        defaults: ['XmlHttpRequest' => true, '_httpCache' => false],
        methods: ['GET']
    )]
    public function quote(Request $request, SalesChannelContext $context): Response
    {
        // A customer's estimate follows their address: the server render stays.
        if ($context->getCustomer() !== null) {
            return $this->reply(['state' => 'customer']);
        }

        $productId = (string) $request->query->get('productId', '');
        if (preg_match(self::PRODUCT_ID_PATTERN, $productId) !== 1) {
            return $this->reply(['state' => 'invalid'], Response::HTTP_BAD_REQUEST);
        }

        // The address feeds only an HMAC-keyed limiter key — never a log line,
        // never the response (keyed, not stored).
        $limiterKey = hash_hmac('sha256', (string) ($request->getClientIp() ?? 'unknown'), $this->kernelSecret);
        if (!$this->rateLimiter->create($limiterKey)->consume()->isAccepted()) {
            return $this->reply(['state' => 'rate_limited'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        // Sales-channel scoped load: a product the visitor may not see has no
        // quote to leak.
        $product = $this->productRepository->search(new Criteria([$productId]), $context)->first();
        if (!$product instanceof SalesChannelProductEntity) {
            return $this->reply(['state' => 'invalid'], Response::HTTP_BAD_REQUEST);
        }

        // The context's country wins when it is not the default one (the same
        // signal ShippingCountryCacheSubscriber puts into the page-cache key) or
        // when the buyer submitted it. The answer carries its tariff, so a card
        // cached for the default country redraws for this one.
        $contextCountryId = $context->getShippingLocation()->getCountry()->getId();
        if ($contextCountryId !== $context->getSalesChannel()->getCountryId() || $this->chosen($request)) {
            return $this->reply([
                'state' => 'persisted',
                'estimate' => ['countryId' => $contextCountryId] + $this->quoteService->quote($context, $contextCountryId, $product),
            ]);
        }

        $iso = $this->countrySource->countryIso($request);
        $country = $iso === null ? null : $this->salesCountries->byIso($iso, $context);
        if ($country === null) {
            // Unknown origin, or a country this sales channel does not deliver
            // to. Said out loud so the storefront can stop showing the default
            // country's quote as if it were the visitor's.
            return $this->reply(['state' => 'unknown']);
        }

        $estimate = $this->quoteService->quote($context, $country->getId(), $product);

        return $this->reply([
            'state' => 'quote',
            'estimate' => ['countryId' => $country->getId()] + $estimate,
        ]);
    }

    private function chosen(Request $request): bool
    {
        return $request->hasSession() && $request->getSession()->get(ShippingCountryChoice::SESSION_KEY, false) === true;
    }

    /**
     * The answer is per-visitor: a cached copy would hand one guest's
     * destination to everyone who follows.
     */
    private function reply(array $payload, int $status = Response::HTTP_OK): JsonResponse
    {
        $response = new JsonResponse($payload, $status);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
