<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Controller;

use Hollywool\Perf\Storefront\Needle\NeedleSizeCategoryResolver;
use Shopware\Core\Content\Product\SalesChannel\Listing\AbstractProductListingRoute;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Shopware\Storefront\Page\GenericPageLoaderInterface;
use Shopware\Storefront\Page\Search\SearchPage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Indexable needle-size listing pages (backlog 9a4434bd, draft).
 *
 * Product-text links used to point at `Krugovye-spicy/?properties=…` — an
 * address robots.txt disallows (Disallow: /*?), that renders noindex,follow
 * and canonicals to the generic category, so the size intent never ranked.
 * Each populated single needle-size page gets its own SEO address
 * (`/needle-size/krugovye/4.5/`), reusing the native category listing with a
 * size property filter. Empty listings stay reachable but are noindex,follow.
 * Option ids come from Resources/config/needle_links.json inside the plugin (a copy of
 * config/text_factory/needle_links.yaml, written by scripts/needle_links.py build, so the
 * container does not depend on the project config directory).
 * The page text is Russian only, so outside ru-RU it is noindex,follow.
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID]])]
class NeedleSizeController extends StorefrontController
{
    private const KIND_SLUGS = [
        'krugovye' => 'круговые',
        'chulochnye' => 'чулочные',
        'pryamye' => 'прямые',
        'semnye' => 'съёмные',
    ];

    private const RUSSIAN_LOCALE = 'ru-RU';

    private readonly string $tableFile;

    public function __construct(
        private readonly GenericPageLoaderInterface $genericPageLoader,
        private readonly AbstractProductListingRoute $listingRoute,
        private readonly NeedleSizeCategoryResolver $categoryResolver,
        ?string $tableFile = null,
    ) {
        $this->tableFile = $tableFile ?? \dirname(__DIR__, 2) . '/Resources/config/needle_links.json';
    }

    // The router matches the path before Symfony's slash redirect, so the address without the
    // trailing slash needs its own route (same pattern as YarnSubstituteController); otherwise
    // it redirects to the slash address and back. frontend.hw.needle.size stays the slash route,
    // which is the canonical address generateUrl() returns.
    #[Route(
        path: '/needle-size/{kindSlug}/{sizeMm}',
        name: 'frontend.hw.needle.size_noslash',
        requirements: ['kindSlug' => 'krugovye|chulochnye|pryamye|semnye', 'sizeMm' => '\d+(?:[.,]\d+)?(?:-\d+(?:[.,]\d+)?)?'],
        options: ['seo' => false],
        defaults: ['_httpCache' => true],
        methods: ['GET']
    )]
    #[Route(
        path: '/needle-size/{kindSlug}/{sizeMm}/',
        name: 'frontend.hw.needle.size',
        requirements: ['kindSlug' => 'krugovye|chulochnye|pryamye|semnye', 'sizeMm' => '\d+(?:[.,]\d+)?(?:-\d+(?:[.,]\d+)?)?'],
        options: ['seo' => false],
        defaults: ['_httpCache' => true],
        methods: ['GET']
    )]
    public function size(string $kindSlug, string $sizeMm, Request $request, SalesChannelContext $context): Response
    {
        $table = $this->needleLinksTable();
        if ($table === null) {
            throw new NotFoundHttpException('needle links table is not built yet');
        }

        $kind = self::KIND_SLUGS[$kindSlug];

        // One size (4.5) or an inclusive range (4-5): both get one indexable page.
        $bounds = array_map(
            static fn (string $part): float => (float) str_replace(',', '.', $part),
            explode('-', $sizeMm),
        );
        $lo = min($bounds);
        $hi = max($bounds);
        $sizeIds = [];
        foreach ($table['size_mm'] as $key => $ids) {
            if ((float) $key >= $lo && (float) $key <= $hi) {
                $sizeIds = array_merge($sizeIds, (array) $ids);
            }
        }
        if (!$sizeIds) {
            throw new NotFoundHttpException(sprintf('no needle sizes in %s mm', $sizeMm));
        }
        $label = $lo === $hi
            ? sprintf('%s спицы %s мм', $kind, (string) $lo)
            : sprintf('%s спицы %s–%s мм', $kind, (string) $lo, (string) $hi);

        $titleLabel = mb_strtoupper(mb_substr($label, 0, 1)) . mb_substr($label, 1);
        $categoryId = $this->categoryResolver->resolve((string) ($table['kind_base'][$kind] ?? ''), $context);
        if ($categoryId === null) {
            throw new NotFoundHttpException(sprintf('category for %s needles not resolvable', $kind));
        }

        $listingRequest = $request->duplicate();
        $listingRequest->query->set('properties', implode('|', $sizeIds));
        $listingRequest->query->set('order', 'name-asc');
        $result = $this->listingRoute->load($categoryId, $listingRequest, $context, new Criteria())->getResult();

        $page = SearchPage::createFrom($this->genericPageLoader->load($request, $context));
        $page->setListing($result);
        $page->setSearchTerm($titleLabel);

        $meta = $page->getMetaInformation();
        $meta->setMetaTitle($titleLabel . ' — купить в интернет-магазине Hollywool');
        $meta->setMetaDescription(sprintf(
            '%s — подборка спиц подходящего размера к выбранной пряже, в наличии на hollywool.eu.',
            $titleLabel,
        ));
        // Title and description are Russian only: other locales must not index them.
        $indexable = $context->getLanguageInfo()->localeCode === self::RUSSIAN_LOCALE && $result->getTotal() > 0;
        $meta->setRobots($indexable ? 'index,follow' : 'noindex,follow');
        // The router already adds the language prefix, so a domain URL in front of it doubled /ru/.
        $meta->setCanonical($this->generateUrl(
            'frontend.hw.needle.size',
            ['kindSlug' => $kindSlug, 'sizeMm' => $sizeMm],
            UrlGeneratorInterface::ABSOLUTE_URL,
        ));

        return $this->renderStorefront('@HollywoolPerf/storefront/page/needle-size/index.html.twig', ['page' => $page]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function needleLinksTable(): ?array
    {
        if (!\is_file($this->tableFile) || !\is_readable($this->tableFile)) {
            return null;
        }

        $raw = \file_get_contents($this->tableFile);
        if ($raw === false) {
            return null;
        }

        $decoded = json_decode($raw, true);

        return \is_array($decoded) ? $decoded : null;
    }

}
