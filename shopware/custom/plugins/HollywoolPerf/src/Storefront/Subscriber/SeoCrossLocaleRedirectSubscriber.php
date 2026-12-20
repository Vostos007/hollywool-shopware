<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Framework\Routing\RequestTransformer;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

class SeoCrossLocaleRedirectSubscriber implements EventSubscriberInterface
{
    /**
     * Removed WordPress-blog articles (P0.3, google-growth-20260818/p01):
     * the blog is gone, Google still sends impressions to 21 of them.
     * Slugs are matched on the LAST path segment, lowercased, so a
     * /fr/<slug> hit resolves to the fr sales-channel base automatically.
     */
    private const LEGACY_ARTICLE_REDIRECTS = [
        'best-knitting-needles-for-beginners' => '/Guides/Knitting-Needles-For-Beginners/',
        'eco-friendly-yarn-options' => '/Guides/Eco-Friendly-Yarn/',
        'how-to-choose-yarn-for-childrens-clothing-a-guide-for-caring-parents' => '/Guides/Baby-Yarn-How-To-Choose/',
        'washing-hand-knitted-items' => '/Guides/',
        'the-ultimate-guide-to-yarn-materials-for-knitting-and-crochet' => '/Guides/Which-Wool-To-Choose/',
        'chunky-yarn-projects' => '/Yarn/Weight/Bulky-Chunky/',
        'what-to-choose-crochet-hook-or-knitting-needles' => '/Guides/Knitting-Needles-For-Beginners/',
        'regia' => '/Yarn/By-Brand/Regia/',
        'knitting-as-a-social-activity-joining-groups-and-kals-knit-alongs' => '/Guides/',
        'how-to-wash-and-care-for-merino-wool-knits' => '/Guides/Merino-Yarn/',
        'yarn-swift-and-winder-reviews' => '/Guides/',
        'bc-garn-bio-balance-the-perfect-yarn-for-light-and-eco-friendly-creations' => '/Guides/BC-Garn-Yarn-Guide/',
        'ravelry-pattern-search-guide' => '/Guides/',
        'how-to-open-new-yarn-for-you' => '/Guides/',
        'exploring-textured-knitting-trends-for-2026' => '/Guides/',
        'sandnes-garn-atlas' => '/Guides/',
        'neutral-color-yarns-trend' => '/Guides/',
        'wool-vs-acrylic-yarn-differences' => '/Guides/Which-Wool-To-Choose/',
        'chunky-yarn-blanket-how-much-needed' => '/Guides/How-Much-Yarn-For-A-Sweater/',
        'cocoknits-yarn-snip-with-leather-cover' => '/Guides/',
        'essential-knitting-tools-every-beginner-needs-in-their-kit' => '/Guides/Knitting-Needles-For-Beginners/',
    ];

    /**
     * Articles with no catalogue or guide equivalent at all (P0.3): keep the
     * URL space honest with 410 instead of a dangling 404 that Google keeps
     * re-crawling, or a redirect to something unrelated.
     */
    private const LEGACY_GONE_SLUGS = [
        'the-best-digital-apps-and-online-communities-for-knitters',
        'best-knitting-apps',
    ];

    public function __construct(
        private readonly Connection $connection
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => ['onKernelResponse', -850],
        ];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        // The storefront error renderer (NotFoundSubscriber::renderErrorPage) duplicates
        // the failing request, adds the 'exception' attribute and handles it with the
        // MAIN_REQUEST flag - so isMainRequest() does not keep us out of it. Whatever we
        // answer there gets cached by NotFoundSubscriber as THE error page for the whole
        // domain+language+context bucket and then leaks onto every future 404 of that
        // bucket (the 2026-08-19 FR catch-all: a mapped legacy slug cached a 301 to
        // /fr/Guides/Baby-Yarn-How-To-Choose/ that served for ANY unknown /fr/ path for
        // the pool TTL). Skip the error render; the outer main request still converts
        // afterwards, where the answer is per-path again.
        if ($request->attributes->has('exception')) {
            return;
        }

        $response = $event->getResponse();
        $status = $response->getStatusCode();
        if ($status !== 404 && $status !== 410) {
            return;
        }

        $request = $event->getRequest();
        $resolvedUri = $request->attributes->get(RequestTransformer::SALES_CHANNEL_RESOLVED_URI);
        $pathInfo = \is_string($resolvedUri) && $resolvedUri !== '' ? $resolvedUri : $request->getPathInfo();
        if ($pathInfo === '' || $pathInfo === '/') {
            return;
        }

        $salesChannelId = null;
        $languageId = null;

        $context = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);
        if ($context instanceof SalesChannelContext) {
            $salesChannelId = $context->getSalesChannelId();
            $languageId = $context->getContext()->getLanguageId();
        } else {
            $salesChannelId = (string) $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID);
        }

        if (empty($salesChannelId) || empty($languageId)) {
            $domainUrl = rtrim($request->getSchemeAndHttpHost() . $this->salesChannelBaseUrl($request), '/');
            $domainRow = $this->connection->fetchAssociative(
                'SELECT LOWER(HEX(sales_channel_id)) AS sc_id, LOWER(HEX(language_id)) AS lang_id FROM sales_channel_domain WHERE url = :url OR url = :urlWithSlash LIMIT 1',
                ['url' => $domainUrl, 'urlWithSlash' => $domainUrl . '/']
            );
            if (\is_array($domainRow)) {
                $salesChannelId = $salesChannelId ?: (string) ($domainRow['sc_id'] ?? '');
                $languageId = $languageId ?: (string) ($domainRow['lang_id'] ?? '');
            }
        }

        if (empty($salesChannelId) || empty($languageId)) {
            return;
        }

        $pathClean = trim($pathInfo, '/');

        $segments = explode('/', $pathClean);
        $slug = end($segments);

        // Legacy maps describe retired single-segment article URLs; matching
        // their slug at any depth hijacked real nested categories (the
        // /de/Yarn/By-Brand/Regia/ redirect onto itself).
        $isSingleSegment = \count($segments) === 1;

        // Retired-without-equivalent articles answer 410 so crawlers drop the
        // URL instead of re-visiting a 404 forever. Same cache discipline as
        // the redirects below: an HTTP-cached 410 from an older map must not
        // outlive a deploy.
        if ($isSingleSegment && \in_array(strtolower($slug), self::LEGACY_GONE_SLUGS, true)) {
            $gone = new Response('', 410);
            $gone->setPrivate();
            $gone->headers->addCacheControlDirective('no-store');
            $gone->headers->addCacheControlDirective('no-cache');
            $gone->headers->addCacheControlDirective('must-revalidate');
            $gone->setMaxAge(0);
            $gone->setSharedMaxAge(0);
            $event->setResponse($gone);

            return;
        }

        $legacyTarget = $isSingleSegment ? (self::LEGACY_ARTICLE_REDIRECTS[strtolower($slug)] ?? null) : null;
        if ($legacyTarget !== null) {
            // Legacy redirects are a thin in-code map that can change with any deploy
            // (new slugs added, targets renamed, the whole block temporarily removed —
            // see commit 074f728f and its revert). The surrounding 404 response is
            // cached by Shopware's HTTP cache layer by default; without explicit
            // no-store directives a stale 301 from a previous code version survives
            // cache:clear:http and shows wrong targets after a deploy that changed
            // the map. Verified 2026-08-10: redis-held 301 from the no-legacy build
            // kept serving long after the legacy branch was restored.
            $response = new RedirectResponse($this->salesChannelBaseUrl($request) . $legacyTarget, 301);
            $response->setPrivate();
            $response->headers->addCacheControlDirective('no-store');
            $response->headers->addCacheControlDirective('no-cache');
            $response->headers->addCacheControlDirective('must-revalidate');
            $response->setMaxAge(0);
            $response->setSharedMaxAge(0);
            $event->setResponse($response);

            return;
        }

        if ($slug === '') {
            return;
        }

        // Search every language of this sales channel. The language ids are
        // bound as literals on purpose: with a subquery MariaDB stops at the
        // language/channel index prefix and reads ~120k rows per language
        // (measured live 05.11: 2335 ms, literals: 2.5 ms). seo_path_info uses
        // a case-insensitive collation, so IN keeps the old LOWER() meaning
        // while the unique index stays usable.
        $languageIds = $this->connection->fetchFirstColumn(
            'SELECT language_id FROM sales_channel_language WHERE sales_channel_id = UNHEX(:salesChannelId)',
            ['salesChannelId' => $salesChannelId],
        );
        if ($languageIds === []) {
            return;
        }

        $matchingSeo = $this->connection->fetchAssociative(
            <<<'SQL'
SELECT route_name, LOWER(HEX(foreign_key)) AS foreign_key
FROM seo_url
WHERE language_id IN (:languageIds)
  AND sales_channel_id = UNHEX(:salesChannelId)
  AND seo_path_info IN (:paths)
  AND is_deleted = 0
ORDER BY LENGTH(seo_path_info) DESC
LIMIT 1
SQL,
            [
                'languageIds' => $languageIds,
                'salesChannelId' => $salesChannelId,
                'paths' => array_values(array_unique([$slug, $pathClean, $pathClean . '/', $slug . '/'])),
            ],
            [
                'languageIds' => ArrayParameterType::BINARY,
                'paths' => ArrayParameterType::STRING,
            ]
        );

        if (!\is_array($matchingSeo) || empty($matchingSeo['foreign_key'])) {
            return;
        }

        $routeName = (string) $matchingSeo['route_name'];
        $foreignKey = (string) $matchingSeo['foreign_key'];

        // Find canonical SEO URL for current language
        $targetSeoPath = $this->connection->fetchOne(
            <<<'SQL'
SELECT seo_path_info
FROM seo_url
WHERE route_name = :routeName
  AND foreign_key = UNHEX(:foreignKey)
  AND sales_channel_id = UNHEX(:salesChannelId)
  AND language_id = UNHEX(:languageId)
  AND is_canonical = 1
  AND is_deleted = 0
LIMIT 1
SQL,
            [
                'routeName' => $routeName,
                'foreignKey' => $foreignKey,
                'salesChannelId' => $salesChannelId,
                'languageId' => $languageId,
            ],
            [
                'routeName' => ParameterType::STRING,
                'foreignKey' => ParameterType::STRING,
                'salesChannelId' => ParameterType::STRING,
                'languageId' => ParameterType::STRING,
            ]
        );

        if (!\is_string($targetSeoPath) || $targetSeoPath === '') {
            return;
        }

        $targetPath = '/' . ltrim($targetSeoPath, '/');
        if (!str_ends_with($targetPath, '/')) {
            $targetPath .= '/';
        }

        $baseUrl = $this->salesChannelBaseUrl($request);
        $redirectUrl = $baseUrl . $targetPath;
        $queryString = $this->originalQueryString($request);
        if ($queryString !== null) {
            $redirectUrl .= '?' . $queryString;
        }

        if ($redirectUrl !== $pathInfo) {
            $event->setResponse(new RedirectResponse($redirectUrl, 301));
        }
    }

    private function salesChannelBaseUrl(Request $request): string
    {
        $baseUrl = $request->attributes->get(RequestTransformer::SALES_CHANNEL_BASE_URL);

        return \is_string($baseUrl) ? rtrim($baseUrl, '/') : rtrim($request->getBaseUrl(), '/');
    }

    private function originalQueryString(Request $request): ?string
    {
        $queryString = $request->getQueryString();
        if ($queryString !== null) {
            return $queryString;
        }

        $originalUri = $request->attributes->get(RequestTransformer::ORIGINAL_REQUEST_URI);
        $queryString = \is_string($originalUri) ? parse_url($originalUri, \PHP_URL_QUERY) : null;

        return \is_string($queryString) && $queryString !== '' ? $queryString : null;
    }
}
