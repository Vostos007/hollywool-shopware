<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Hollywool\Perf\Storefront\YarnSubstitute\ExternalYarnAlternativesRegistry;
use Hollywool\Perf\Storefront\YarnSubstitute\YarnGuideMetaTitle;
use Hollywool\Perf\Storefront\YarnSubstitute\YarnGuideSourceLoader;
use Hollywool\Perf\Storefront\YarnSubstitute\YarnGuideSlug;
use Hollywool\Perf\Storefront\YarnSubstitute\YarnGuideSourceResolver;
use Hollywool\Perf\Storefront\YarnSubstitute\YarnSubstituteMatcher;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\AndFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Shopware\Storefront\Page\GenericPageLoaderInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Programmatic-SEO guide pages (ADR-0012 §4).
 *
 * Uses the SAME matcher as the PDP subscriber — strict gauge+composition
 * equality. Data-driven: spec fields come from product customFields, not
 * hardcoded values.
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID]])]
class YarnSubstituteController extends StorefrontController
{
    private const YARN_CATEGORY_ID = '019db030f3157085bb9f466790c4c4a5';

    /**
     * Guides shown per page of the hub. The list is long — 538 yarn lines qualify today —
     * and every one of them without stored specs costs an extra query further down, so the
     * hub is served in slices instead of all at once.
     */
    private const HUB_PAGE_SIZE = 100;

    /** Shared by the count and the slice, so the pager can never disagree with the list. */
    private const HUB_YARN_SOURCE = <<<SQL
        FROM product p
        INNER JOIN product_translation pt ON p.id = pt.product_id AND pt.product_version_id = p.version_id AND pt.language_id = UNHEX("2fbb5fe2e29a4d70aa5854ce7ce3e20b")
        WHERE p.active = 1 AND p.parent_id IS NULL AND p.version_id = UNHEX("0fa91ce3e96a4bc2be4bd9ce752c3425")
          AND p.category_tree LIKE :yarnCat
          AND pt.name NOT LIKE "%Pattern%"
          AND pt.name NOT LIKE "%Einzelanleitung%"
          AND pt.name NOT LIKE "%Anleitung%"
          AND pt.name NOT LIKE "%Heft%"
          AND pt.name NOT LIKE "%Buch%"
          AND pt.name NOT LIKE "%Book%"
          AND pt.name NOT LIKE "%Magazin%"
          AND pt.name NOT LIKE "%Einzel-Anleitung%"
          AND pt.name NOT LIKE "%Faltblatt%"
        SQL;

    public function __construct(
        private readonly Connection $connection,
        private readonly YarnSubstituteMatcher $matcher,
        private readonly EntityRepository $adminProductRepository,
        private readonly GenericPageLoaderInterface $pageLoader,
        private readonly TranslatorInterface $translator,
        private readonly ExternalYarnAlternativesRegistry $externalAlternatives,
        private readonly YarnGuideSourceLoader $sourceLoader,
        private readonly YarnGuideSourceResolver $sourceResolver,
    ) {
    }

    #[Route(path: '/Guides/Yarn-Substitutes/{yarnSlug}', name: 'frontend.guide.yarn_substitutes', options: ['seo' => false], defaults: ['_httpCache' => true], methods: ['GET'])]
    #[Route(path: '/Guides/Yarn-Substitutes/{yarnSlug}/', name: 'frontend.guide.yarn_substitutes_slash', options: ['seo' => false], defaults: ['_httpCache' => true], methods: ['GET'])]
    #[Route(path: '/hollywool/yarn-substitutes/{yarnSlug}', name: 'frontend.hollywool.yarn_substitutes_direct', options: ['seo' => false], defaults: ['_httpCache' => true], methods: ['GET'])]
    #[Route(path: '/hollywool/yarn-substitutes/{yarnSlug}/', name: 'frontend.hollywool.yarn_substitutes_direct_slash', options: ['seo' => false], defaults: ['_httpCache' => true], methods: ['GET'])]
    public function substitutes(string $yarnSlug, SalesChannelContext $context, Request $request): Response
    {
        return $this->renderGuide($yarnSlug, $context, $request, 'substitutes');
    }

    #[Route(path: '/Guides/What-To-Knit/{yarnSlug}', name: 'frontend.guide.what_to_knit', options: ['seo' => false], defaults: ['_httpCache' => true], methods: ['GET'])]
    #[Route(path: '/Guides/What-To-Knit/{yarnSlug}/', name: 'frontend.guide.what_to_knit_slash', options: ['seo' => false], defaults: ['_httpCache' => true], methods: ['GET'])]
    #[Route(path: '/hollywool/what-to-knit/{yarnSlug}', name: 'frontend.hollywool.what_to_knit_direct', options: ['seo' => false], defaults: ['_httpCache' => true], methods: ['GET'])]
    #[Route(path: '/hollywool/what-to-knit/{yarnSlug}/', name: 'frontend.hollywool.what_to_knit_direct_slash', options: ['seo' => false], defaults: ['_httpCache' => true], methods: ['GET'])]
    public function whatToKnit(string $yarnSlug, SalesChannelContext $context, Request $request): Response
    {
        return $this->renderGuide($yarnSlug, $context, $request, 'what_to_knit');
    }

    /**
     * Shared render for both guide routes.
     */
    private function renderGuide(string $yarnSlug, SalesChannelContext $context, Request $request, string $pageType): Response
    {
        if ($pageType === 'substitutes') {
            $external = $this->externalAlternatives->findBySlug($yarnSlug);
            if ($external !== null) {
                return $this->renderExternalSubstituteGuide($external, $yarnSlug, $context, $request);
            }
        }

        $source = $this->findSourceYarn($yarnSlug, $context);
        if (!$source) {
            throw $this->createNotFoundException('Yarn not found.');
        }

        $customFields = $source->getCustomFields() ?? [];
        $specs = $this->extractSpecs($customFields);

        $yarnName = $source->getTranslated()['name'] ?? $source->getName() ?? ucwords(str_replace('-', ' ', $yarnSlug));
        // Canonical address only when the guide route opens it back (round-trip);
        // a renamed line whose canonical slug no longer resolves must not 301
        // visitors into its own 404 - the page stays on the resolving address.
        $canonicalSlug = $this->sourceLoader->resolvableGuideSlug($source, $context) ?? $yarnSlug;
        $guidePath = ($pageType === 'substitutes' ? '/Guides/Yarn-Substitutes/' : '/Guides/What-To-Knit/') . $canonicalSlug;
        $domainUrl = $this->currentSalesChannelDomainUrl($context)
            ?? rtrim($request->getSchemeAndHttpHost() . $request->getBaseUrl(), '/');
        if ($yarnSlug !== $canonicalSlug) {
            return $this->redirect($domainUrl . $guidePath, Response::HTTP_MOVED_PERMANENTLY);
        }

        // Two tiers, because the page speaks to a knitter deciding what to cast on: an exact
        // substitute may be swapped without thinking, a close one only once she has read what
        // differs. Merging them into one list is how a shop quietly overstates what it knows.
        $tiers = $this->matcher->findSubstituteTiers($source);
        $substitutes = $this->matcher->mergeTiers($source, $tiers);
        $page = $this->pageLoader->load($request, $context);
        $hasSubstitutes = $substitutes->count() > 0;
        $titleKey = $pageType === 'substitutes'
            ? ($hasSubstitutes ? 'hollywool.guide.substitutesTitle' : 'hollywool.guide.substitutesEmptyTitle')
            : 'hollywool.guide.whatToKnitTitle';
        $descriptionKey = $pageType === 'substitutes'
            ? ($hasSubstitutes ? 'hollywool.guide.substitutesMetaDescription' : 'hollywool.guide.noVerifiedSubstitutes')
            : 'hollywool.guide.whatToKnitSubtitle';
        // The guide is about a yarn line, not about one ball of it: the page heading already
        // drops the colourway, and the title a search engine shows has to match it.
        $lineName = $this->lineName($yarnName);
        $meta = $page->getMetaInformation();
        $metaTitle = $pageType === 'substitutes' && $hasSubstitutes
            ? YarnGuideMetaTitle::select($lineName, $this->translator->trans(...))
            : $this->translator->trans($titleKey, ['%yarn%' => $lineName]);
        $meta->setMetaTitle($metaTitle);
        $meta->setMetaDescription($this->translator->trans($descriptionKey, ['%yarn%' => $lineName]));
        $meta->setCanonical($domainUrl . $guidePath);
        $meta->setRobots($substitutes->count() > 0 ? 'index,follow' : 'noindex,follow');

        // Prices ride the already-hydrated matcher entities (parent + loaded
        // children), so the guide never pays an extra query per substitute.
        return $this->renderStorefront('@Storefront/storefront/page/content/yarn_substitutes.html.twig', [
            'page' => $page,
            'yarnName' => $yarnName,
            'yarnSlug' => $yarnSlug,
            'sourceSpecs' => $specs,
            'ravelryContent' => $this->extractRavelryContent($customFields),
            'substitutes' => $substitutes,
            'exactMatches' => $tiers['exact'],
            'closeMatches' => $tiers['close'],
            'differsBy' => $tiers['differsBy'],
            'substitutePrices' => $this->substitutePrices(
                array_merge(iterator_to_array($tiers['exact']), iterator_to_array($tiers['close'])),
                $context
            ),
            'pageType' => $pageType,
            'guideHreflang' => $this->guideHreflang($context, $guidePath),
        ]);
    }

    /**
     * @param array<string, mixed> $guide
     */
    private function renderExternalSubstituteGuide(
        array $guide,
        string $yarnSlug,
        SalesChannelContext $context,
        Request $request
    ): Response {
        $guidePath = '/Guides/Yarn-Substitutes/' . $yarnSlug;
        $domainUrl = $this->currentSalesChannelDomainUrl($context)
            ?? rtrim($request->getSchemeAndHttpHost() . $request->getBaseUrl(), '/');

        foreach (['primary', 'secondary'] as $tier) {
            $path = $guide['alternatives'][$tier]['product_path'] ?? null;
            if (\is_string($path) && $path !== '') {
                $guide['alternatives'][$tier]['url'] = $domainUrl . $path;
            }
        }

        $page = $this->pageLoader->load($request, $context);
        $content = ExternalYarnAlternativesRegistry::localizedContent($guide, $context->getLanguageInfo()->localeCode);
        $guide['localized'] = $content;
        $title = $content['title'] !== '' ? $content['title'] : (string) ($guide['source']['label'] ?? $yarnSlug);
        $description = $content['description'];

        $meta = $page->getMetaInformation();
        $meta->setMetaTitle($title . ' | Hollywool');
        $meta->setMetaDescription($description);
        $meta->setCanonical($domainUrl . $guidePath);
        $meta->setRobots($content['indexable'] ? 'index,follow' : 'noindex,follow');

        return $this->renderStorefront('@Storefront/storefront/page/content/yarn_substitutes_external.html.twig', [
            'page' => $page,
            'externalGuide' => $guide,
            'yarnSlug' => $yarnSlug,
            'guideHreflang' => $this->guideHreflang($context, $guidePath),
        ]);
    }

    /**
     * @return list<array{locale: string, url: string}>
     */
    private function guideHreflang(SalesChannelContext $context, string $guidePath): array
    {
        $locales = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(language.id)), locale.code FROM language INNER JOIN locale ON locale.id = language.locale_id'
        );
        $links = [];

        foreach ($context->getSalesChannel()->getDomains() as $domain) {
            $locale = $locales[strtolower($domain->getLanguageId())] ?? null;
            $domainUrl = rtrim($domain->getUrl(), '/');
            if (!\is_string($locale)) {
                continue;
            }
            if (isset($links[$locale]) && (!str_starts_with($domainUrl, 'https://') || str_starts_with($links[$locale]['url'], 'https://'))) {
                continue;
            }
            $links[$locale] = [
                'locale' => $locale,
                'url' => $domainUrl . $guidePath,
            ];
        }

        // x-default marks the entry for locales without their own link — the
        // same rule the core HreflangLoader applies to every storefront page —
        // so meta.html.twig needs no template change to emit it on guides.
        if (isset($links['en-GB'])) {
            $links['x-default'] = [
                'locale' => 'x-default',
                'url' => $links['en-GB']['url'],
            ];
        }

        return array_values($links);
    }

    private function currentSalesChannelDomainUrl(SalesChannelContext $context): ?string
    {
        $fallback = null;
        foreach ($context->getSalesChannel()->getDomains() as $domain) {
            if ($domain->getLanguageId() !== $context->getLanguageId()) {
                continue;
            }

            $url = rtrim($domain->getUrl(), '/');
            if (str_starts_with($url, 'https://')) {
                return $url;
            }
            $fallback ??= $url;
        }

        return $fallback;
    }

    /**
     * Lowest positive gross price per purchasable substitute, in the visitor's currency.
     *
     * Variant families (childCount > 0 or loaded children) are queried in ONE batched
     * DBAL query across ALL active variants with available_stock > 0 (using
     * COALESCE(child.price, parent.price) for inherited variant prices) so the
     * matcher's 8-child hydration cap can never hide a cheaper in-stock variant.
     * `isFrom` is true only when in-stock variants differ in price (max > min).
     * Standalone products use their own price only when active with positive
     * availableStock. Unresolvable prices are omitted, never fabricated.
     *
     * @param list<\Shopware\Core\Content\Product\ProductEntity> $candidates
     * @return array<string, array{gross: float, currencyIso: string, isFrom: bool}>
     */
    private function substitutePrices(iterable $candidates, SalesChannelContext $context): array
    {
        $currencyId = strtolower($context->getCurrencyId());
        $currencyIso = (string) $context->getCurrency()->getIsoCode();
        $prices = [];
        $familyIds = [];

        foreach ($candidates as $candidate) {
            $children = $candidate->getChildren();
            $childCount = \method_exists($candidate, 'getChildCount') ? ($candidate->getChildCount() ?? 0) : 0;
            $hasChildren = $childCount > 0 || ($children !== null && \count($children) > 0);

            if ($hasChildren) {
                $familyIds[] = strtolower($candidate->getId());
                continue;
            }

            if (!$this->isStandalonePurchasable($candidate)) {
                continue;
            }
            $parent = $this->grossForCurrency($candidate, $currencyId);
            if ($parent !== null && $parent > 0.0) {
                $prices[$candidate->getId()] = ['gross' => $parent, 'currencyIso' => $currencyIso, 'isFrom' => false];
            }
        }

        if ($familyIds !== []) {
            $versionId = \method_exists($context, 'getContext')
                ? $context->getContext()->getVersionId()
                : '0fa91ce3e96a4bc2be4bd9ce752c3425';
            $boundsByParent = [];
            foreach ($this->fetchVariantPricesByParentIds(array_values(array_unique($familyIds)), $versionId) as $row) {
                $pid = strtolower((string) ($row['parent_id'] ?? ''));
                $gross = $this->grossFromPriceJson($row['price_json'] ?? null, $currencyId);
                if ($pid === '' || $gross === null || $gross <= 0.0) {
                    continue;
                }
                if (!isset($boundsByParent[$pid])) {
                    $boundsByParent[$pid] = ['min' => $gross, 'max' => $gross];
                } else {
                    $boundsByParent[$pid]['min'] = min($boundsByParent[$pid]['min'], $gross);
                    $boundsByParent[$pid]['max'] = max($boundsByParent[$pid]['max'], $gross);
                }
            }
            foreach ($boundsByParent as $pid => $bounds) {
                $prices[$pid] = [
                    'gross' => $bounds['min'],
                    'currencyIso' => $currencyIso,
                    'isFrom' => $bounds['max'] > $bounds['min'],
                ];
            }
        }

        return $prices;
    }

    /**
     * Whether a standalone (non-variant) product is actually purchasable in Shopware:
     * active, positive stock, maxPurchase (if set) >= minPurchase, and when isCloseout
     * is enabled, availableStock >= minPurchase.
     */
    private function isStandalonePurchasable(\Shopware\Core\Content\Product\ProductEntity $candidate): bool
    {
        $stock = $candidate->getAvailableStock();
        if (!$candidate->getActive() || $stock === null || $stock <= 0) {
            return false;
        }

        $rawMin = \method_exists($candidate, 'getMinPurchase') ? $candidate->getMinPurchase() : null;
        $minPurchase = max(1, (int) ($rawMin ?? 1));

        $maxPurchase = \method_exists($candidate, 'getMaxPurchase') ? $candidate->getMaxPurchase() : null;
        if ($maxPurchase !== null && (int) $maxPurchase < $minPurchase) {
            return false;
        }

        $isCloseout = (bool) (\method_exists($candidate, 'getIsCloseout') ? ($candidate->getIsCloseout() ?? false) : false);
        if ($isCloseout && $stock < $minPurchase) {
            return false;
        }

        return true;
    }

    /**
     * One batched query for all actually purchasable in-stock variants of the
     * displayed substitute families (respecting Shopware inheritance of active,
     * price, min_purchase, max_purchase, and is_closeout).
     *
     * @param list<string> $parentIds lowercase 32-hex product UUIDs
     * @return list<array<string, mixed>>
     */
    private function fetchVariantPricesByParentIds(array $parentIds, string $versionId): array
    {
        $validIds = array_values(array_filter(
            $parentIds,
            static fn(string $id): bool => preg_match('/^[0-9a-f]{32}$/', $id) === 1
        ));
        if ($validIds === [] || preg_match('/^[0-9a-f]{32}$/i', $versionId) !== 1) {
            return [];
        }

        $params = ['versionId' => strtolower($versionId)];
        $placeholders = [];
        foreach ($validIds as $idx => $pid) {
            $key = 'pid' . $idx;
            $params[$key] = $pid;
            $placeholders[] = 'UNHEX(:' . $key . ')';
        }

        $minPurchaseExpr = 'CASE WHEN COALESCE(c.min_purchase, p.min_purchase, 1) > 1 '
            . 'THEN COALESCE(c.min_purchase, p.min_purchase, 1) ELSE 1 END';

        $sql = 'SELECT LOWER(HEX(c.parent_id)) AS parent_id, COALESCE(c.price, p.price) AS price_json '
            . 'FROM product c '
            . 'INNER JOIN product p ON p.id = c.parent_id AND p.version_id = c.version_id '
            . 'WHERE c.version_id = UNHEX(:versionId) '
            . 'AND c.parent_id IN (' . implode(', ', $placeholders) . ') '
            . 'AND COALESCE(c.active, p.active) = 1 '
            . 'AND c.available_stock > 0 '
            . 'AND (COALESCE(c.max_purchase, p.max_purchase) IS NULL '
            . 'OR COALESCE(c.max_purchase, p.max_purchase) >= (' . $minPurchaseExpr . ')) '
            . 'AND (COALESCE(c.is_closeout, p.is_closeout, 0) = 0 '
            . 'OR c.available_stock >= (' . $minPurchaseExpr . '))';

        return $this->connection->fetchAllAssociative($sql, $params);
    }

    /** Extract positive gross price for currencyId from Shopware's product.price JSON column. */
    private function grossFromPriceJson(mixed $priceJson, string $currencyId): ?float
    {
        if (!\is_string($priceJson) || $priceJson === '') {
            return null;
        }
        $decoded = json_decode($priceJson, true);
        if (!\is_array($decoded)) {
            return null;
        }
        $entry = $decoded['c' . $currencyId] ?? null;
        if (\is_array($entry) && \is_numeric($entry['gross'] ?? null)) {
            return (float) $entry['gross'];
        }
        foreach ($decoded as $item) {
            if (\is_array($item)
                && strtolower((string) ($item['currencyId'] ?? '')) === $currencyId
                && \is_numeric($item['gross'] ?? null)) {
                return (float) $item['gross'];
            }
        }

        return null;
    }

    /** Gross price of one hydrated product for the visitor's currency, or null. */
    private function grossForCurrency(\Shopware\Core\Content\Product\ProductEntity $product, string $currencyId): ?float
    {
        foreach ($product->getPrice() ?? [] as $price) {
            if (strtolower($price->getCurrencyId()) === $currencyId && \is_numeric($price->getGross())) {
                return (float) $price->getGross();
            }
        }

        return null;
    }

    #[Route(path: '/Guides/Yarn-Substitutes', name: 'frontend.guide.yarn_substitutes_hub', options: ['seo' => false], defaults: ['_httpCache' => false], methods: ['GET'])]
    #[Route(path: '/Guides/Yarn-Substitutes/', name: 'frontend.guide.yarn_substitutes_hub_slash', options: ['seo' => false], defaults: ['_httpCache' => false], methods: ['GET'])]
    public function substitutesHub(SalesChannelContext $context, Request $request): Response
    {
        $page = $this->pageLoader->load($request, $context);
        $hubPath = '/Guides/Yarn-Substitutes';

        $yarnCat = '%' . self::YARN_CATEGORY_ID . '%';

        $total = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM (SELECT DISTINCT p.id ' . self::HUB_YARN_SOURCE . ') counted',
            ['yarnCat' => $yarnCat]
        );
        $pageCount = max(1, (int) ceil($total / self::HUB_PAGE_SIZE));
        $pageNumber = max(1, $request->query->getInt('p', 1));
        if ($pageNumber > $pageCount) {
            $pageNumber = $pageCount;
        }

        // The tiebreaker keeps the order total: two yarns sharing a name must not swap places
        // between two requests, or one of them shows up on both pages and the other on neither.
        $ids = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT LOWER(HEX(p.id)) ' . self::HUB_YARN_SOURCE . '
             ORDER BY SUBSTRING_INDEX(pt.name, " ", 1) ASC, pt.name ASC, p.id ASC
             LIMIT :hubLimit OFFSET :hubOffset',
            [
                'yarnCat' => $yarnCat,
                'hubLimit' => self::HUB_PAGE_SIZE,
                'hubOffset' => ($pageNumber - 1) * self::HUB_PAGE_SIZE,
            ],
            [
                'hubLimit' => ParameterType::INTEGER,
                'hubOffset' => ParameterType::INTEGER,
            ]
        );

        $criteria = new Criteria($ids);
        $criteria->addAssociation('manufacturer');
        $criteria->addAssociation('cover.media');

        $yarnEntities = $this->adminProductRepository->search($criteria, Context::createDefaultContext())->getEntities();

        $validYarns = new ProductCollection();
        $yarnGuideSlugs = [];
        foreach ($yarnEntities as $yarn) {
            $cf = $yarn->getCustomFields() ?? [];
            $specs = $this->extractSpecs($cf);
            if (empty($specs['composition']) && empty($specs['gauge'])) {
                $propSpecs = $this->matcher->loadSpecsFromPropertyGroups($yarn->getParentId() ?? $yarn->getId());
                if (!empty($propSpecs)) {
                    $cf = array_merge($propSpecs, $cf);
                    $specs = $this->extractSpecs($cf);
                }
            }
            if (!empty($specs['composition']) || !empty($specs['gauge'])) {
                $guideSlug = YarnGuideSlug::fromProduct($yarn);
                if ($guideSlug !== '') {
                    $validYarns->add($yarn);
                    $yarnGuideSlugs[$yarn->getId()] = $guideSlug;
                }
            }
        }

        // One address or none: a hub card may only link a guide the route opens
        // back (round-trip through the resolver, the same invariant the guide
        // sitemap enforces). Duplicated yarn lines - two active parents sharing
        // one name - resolve ambiguously and 404 on purpose; renamed lines
        // ("Sale Farben" truncated by YarnGuideSlug) do not resolve either.
        // Those cards are dropped, not published dead (SEO P1, audit 12.11).
        $resolvedSlugs = $this->sourceResolver->resolveProductIds(array_values($yarnGuideSlugs), $context->getLanguageId());
        $publishableYarns = new ProductCollection();
        $publishableSlugs = [];
        foreach ($validYarns as $yarn) {
            $guideSlug = $yarnGuideSlugs[$yarn->getId()] ?? '';
            if ($guideSlug !== '' && ($resolvedSlugs[$guideSlug] ?? null) === $yarn->getId()) {
                $publishableYarns->add($yarn);
                $publishableSlugs[$yarn->getId()] = $guideSlug;
            }
        }
        $validYarns = $publishableYarns;
        $yarnGuideSlugs = $publishableSlugs;

        $hubTitle = $this->translator->trans('hollywool.guide.hubTitle');
        if ($hubTitle === 'hollywool.guide.hubTitle') {
            $hubTitle = 'All Yarn Substitute Guides';
        }
        $hubSubtitle = $this->translator->trans('hollywool.guide.hubSubtitle');
        if ($hubSubtitle === 'hollywool.guide.hubSubtitle') {
            $hubSubtitle = 'Find a verified substitute for your yarn — matched by gauge and composition.';
        }

        $meta = $page->getMetaInformation();
        $meta->setMetaTitle($hubTitle . ' | Hollywool');
        $meta->setMetaDescription($hubSubtitle);
        $hubDomainUrl = $this->currentSalesChannelDomainUrl($context)
            ?? rtrim($request->getSchemeAndHttpHost() . $request->getBaseUrl(), '/');
        $hubUrl = $hubDomainUrl . $hubPath;
        // Every page is its own canonical: page two is not a duplicate of page one, and
        // pointing them all at the first page would hide the rest from search entirely.
        $meta->setCanonical($pageNumber > 1 ? $hubUrl . '?p=' . $pageNumber : $hubUrl);
        $meta->setRobots('index,follow');

        $externalGuides = [];
        if ($pageNumber === 1) {
            foreach ($this->externalAlternatives->slugs() as $externalSlug) {
                $external = $this->externalAlternatives->findBySlug($externalSlug);
                $label = \is_array($external) ? trim((string) ($external['source']['label'] ?? '')) : '';
                if ($label === '') {
                    continue;
                }
                $externalGuides[] = ['slug' => $externalSlug, 'label' => $label];
            }
        }

        return $this->renderStorefront('@Storefront/storefront/page/content/yarn_substitutes_hub.html.twig', [
            'page' => $page,
            'yarns' => $validYarns,
            'yarnGuideSlugs' => $yarnGuideSlugs,
            'externalGuides' => $externalGuides,
            'guideHreflang' => $this->guideHreflang($context, $hubPath),
            'hubPath' => $hubPath,
            'hubCanonicalBase' => $hubUrl,
            'hubPageNumber' => $pageNumber,
            'hubPageCount' => $pageCount,
            'hubTotal' => $total,
        ]);
    }

    /** Strip the colourway and the pack note a variant name carries: "… col. 2155 ca. 420 m 100 g". */
    private function lineName(string $name): string
    {
        // Match YarnGuideSlug's identity: a dash can introduce a distinct
        // collection (Signature 4ply – Butterflies), not just a colour suffix.
        foreach ([' col.', ' Col.', ' Farbe', ' цвет', ' цв.', ' ca.', ' Art.'] as $separator) {
            $position = mb_strpos($name, $separator);
            if ($position !== false && $position > 0
                && trim(mb_substr($name, $position + mb_strlen($separator))) !== '') {
                $name = mb_substr($name, 0, $position);
            }
        }

        return YarnGuideSlug::trimBoundarySeparators($name);
    }

    /** Resolve source yarn by an exact slug alias and inherit specs from variants if needed. */
    private function findSourceYarn(string $yarnSlug, SalesChannelContext $context): ?\Shopware\Core\Content\Product\ProductEntity
    {
        return $this->sourceLoader->load($yarnSlug, $context);
    }

    /**
     * @param array<string, mixed> $customFields
     * @return array{gauge: ?string, needle: ?string, composition: ?string, yardage: ?string}
     */
    private function extractSpecs(array $customFields): array
    {
        $gaugeMin = $customFields['hollywool_yarn_specs_gauge_stitches_min_per_10cm'] ?? null;
        $gaugeMax = $customFields['hollywool_yarn_specs_gauge_stitches_max_per_10cm'] ?? $gaugeMin;
        $gauge = null;
        if (is_numeric($gaugeMin) && is_numeric($gaugeMax)) {
            $gauge = ((float) $gaugeMin === (float) $gaugeMax)
                ? "{$gaugeMin} sts / 10 cm"
                : "{$gaugeMin}–{$gaugeMax} sts / 10 cm";
        }

        return [
            'gauge' => $gauge,
            'needle' => $this->formatRange($customFields, 'hollywool_yarn_specs_needle_size_min', 'hollywool_yarn_specs_needle_size_max', 'mm'),
            'composition' => $this->scalarString($customFields, 'hollywool_yarn_specs_composition'),
            'yardage' => $this->formatYardage($customFields),
        ];
    }

    private function formatYardage(array $customFields): ?string
    {
        $meters = $customFields['hollywool_yarn_specs_yardage_meters'] ?? null;
        $grams = $customFields['hollywool_yarn_specs_skein_weight_grams'] ?? $customFields['hollywool_yarn_specs_weight_grams'] ?? $customFields['hollywool_yarn_specs_ball_weight_grams'] ?? null;

        if (is_numeric($meters) && (float) $meters > 0) {
            $mVal = (int) $meters;
            if (is_numeric($grams) && (float) $grams > 0) {
                $gVal = (int) $grams;
                return "{$mVal} m / {$gVal} g";
            }
            return "{$mVal} m";
        }
        if (\is_string($meters) && !empty($meters)) {
            return $meters;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $customFields
     * @return array{gauge: ?string, needle: ?string, notes: array<mixed>, top_patterns: array<mixed>}
     */
    private function extractRavelryContent(array $customFields): array
    {
        return [
            'gauge' => $this->scalarString($customFields, 'hollywool_ravelry_gauge'),
            'needle' => $this->scalarString($customFields, 'hollywool_ravelry_needle_size'),
            'notes' => \is_array($customFields['hollywool_ravelry_notes'] ?? null) ? $customFields['hollywool_ravelry_notes'] : [],
            'top_patterns' => \is_array($customFields['hollywool_ravelry_top_patterns'] ?? null) ? $customFields['hollywool_ravelry_top_patterns'] : [],
        ];
    }

    private function formatRange(array $customFields, string $minKey, string $maxKey, string $unit): ?string
    {
        $min = $customFields[$minKey] ?? null;
        $max = $customFields[$maxKey] ?? null;
        if (!is_numeric($min) && !is_numeric($max)) {
            return null;
        }
        $lo = $min ?? $max;
        $hi = $max ?? $min;

        return ((string) $lo === (string) $hi) ? "{$lo} {$unit}" : "{$lo}–{$hi} {$unit}";
    }

    private function scalarString(array $customFields, string $key): ?string
    {
        if (!isset($customFields[$key])) {
            return null;
        }
        $value = $customFields[$key];

        return \is_string($value) ? trim($value) : (\is_scalar($value) ? (string) $value : null);
    }
}
