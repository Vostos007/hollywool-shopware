<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Controller;

use Hollywool\Perf\Storefront\GeoIp\GeoIpCountryReader;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Hands the storefront the one value it cannot read for itself: the visitor's
 * country. Storefront pages are served from the HTTP cache, so anything decided
 * per visitor has to arrive outside that cached body.
 *
 * The response carries a two-letter country code and nothing else — no city, no
 * coordinates, and the IP is never written to a log or to the database.
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID]])]
class LocaleSuggestionController extends StorefrontController
{
    public const ENABLED_CONFIG = 'HollywoolPerf.config.localeSuggestionEnabled';

    public function __construct(
        private readonly GeoIpCountryReader $geoIpCountryReader,
        private readonly SystemConfigService $systemConfigService
    ) {
    }

    #[Route(
        path: '/hollywool/locale-suggestion',
        name: 'frontend.hollywool.locale_suggestion',
        defaults: ['XmlHttpRequest' => true, '_httpCache' => false],
        methods: ['GET']
    )]
    public function country(Request $request, SalesChannelContext $context): Response
    {
        // The kill switch lives in the answer, not in a second channel to the
        // browser: switched off, the endpoint says nothing and the popup cannot
        // exist. Nothing else has to know the flag.
        if (!$this->systemConfigService->getBool(self::ENABLED_CONFIG, $context->getSalesChannelId())) {
            return $this->uncacheable(new Response('', Response::HTTP_NO_CONTENT));
        }

        return $this->uncacheable(new JsonResponse(['country' => $this->geoIpCountryReader->fromRequest($request)]));
    }

    /**
     * A cached copy of this answer would hand the first visitor's country to
     * everyone who follows, which is both wrong and a small leak. Marked
     * explicitly rather than left to the route flag alone.
     */
    private function uncacheable(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
