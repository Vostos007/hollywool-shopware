<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Real product suggestions after a quiz round: the topics the round played map
 * onto keyword matches over the product names, the products come from the
 * standard product repository and must be active, visible in the current sales
 * channel, available and in stock. The controller builds detail URLs from
 * the product IDs in its storefront routing context.
 */
final class QuizProductSuggester
{
    /** @var array<string, list<string>> */
    private const TOPIC_KEYWORDS = [
        'fibers' => [
            'merino', 'mohair', 'alpaca', 'cashmere', 'kaschmir', 'cotton', 'baumwolle',
            'coton', 'linen', 'leinen', 'seide', 'silk', 'soie', 'bamboo', 'bambus', 'шерсть', 'мохер', 'альпака', 'хлопок',
            'viscose', 'wool', 'wolle', 'laine', 'garn', 'yarn',
        ],
        'needles' => [
            'nadel', 'needle', 'aiguille', 'rundnadel', 'stricknadel', 'häkelnadel',
            'hakelnadel', 'circular needle', 'вязальные спицы', 'спицы',
        ],
        'socks' => ['socken', 'sock', 'chaussette', 'regia', 'sockenwolle', 'носочная'],
        'care' => [
            'wash', 'pflege', 'care', 'soin', 'lanolin', 'seife', 'soap', 'savon',
            'blocking', 'spannmatte', 'brosse', 'для стирки', 'для блокировки',
        ],
        'brands' => [
            'drops', 'novita', 'rowan', 'sandnes', 'schachenmayr', 'lana grossa',
            'regia', 'sirdar', 'bc garn', 'lamana',
        ],
    ];

    private const CANDIDATE_LIMIT = 60;
    private const MAX_PAGES = 5;
    private const MIN_THUMBNAIL_WIDTH = 240;

    public function __construct(
        private readonly SalesChannelRepository $products,
        private readonly ?CacheInterface $cache = null,
    ) {
    }

    /**
     * @param list<string> $topics
     *
     * @return list<array{id: string, name: string, cover: ?string, price: float}>
     */
    public function suggest(SalesChannelContext $context, array $topics): array
    {
        $topics = array_values(array_intersect(array_keys(self::TOPIC_KEYWORDS), $topics));
        if ($topics === []) {
            return [];
        }
        if ($this->cache === null) {
            return $this->loadSuggestions($context, $topics);
        }

        $location = $context->getShippingLocation();
        $rounding = $context->getItemRounding();
        $key = 'hw.quiz-products.v2.' . hash('sha256', json_encode([
            $context->getSalesChannelId(), $context->getLanguageIdChain(), $context->getCurrencyId(),
            $context->getRuleIds(), $context->getTaxState(), $topics,
            $location->getCountry()->getId(), $location->getState()?->getId(), $location->getAddress()?->getZipcode(),
            $rounding->getDecimals(), $rounding->getInterval(), $rounding->roundForNet(),
        ], JSON_THROW_ON_ERROR));

        return $this->cache->get($key, function ($item) use ($context, $topics): array {
            $item->expiresAfter(60);

            return $this->loadSuggestions($context, $topics);
        });
    }

    /**
     * @param list<string> $topics
     * @return list<array{id: string, name: string, cover: ?string, price: float}>
     */
    private function loadSuggestions(SalesChannelContext $context, array $topics): array
    {
        $keywords = [];
        foreach ($topics as $topic) {
            foreach (self::TOPIC_KEYWORDS[$topic] as $keyword) {
                $keywords[] = $keyword;
            }
        }
        $criteria = new Criteria();
        $criteria->addFilter(new ProductAvailableFilter($context->getSalesChannelId()));
        $criteria->addFilter(new EqualsFilter('product.available', true));
        $criteria->addFilter(new RangeFilter('product.stock', [RangeFilter::GT => 0]));
        $matches = array_map(static fn (string $word): ContainsFilter => new ContainsFilter('product.name', $word), array_unique($keywords));
        if (\in_array('brands', $topics, true)) {
            foreach (self::TOPIC_KEYWORDS['brands'] as $brand) {
                $matches[] = new ContainsFilter('product.manufacturer.name', $brand);
            }
        }
        $criteria->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, $matches));
        $criteria->addAssociation('cover.media.thumbnails');
        $criteria->addSorting(new FieldSorting('product.id'));
        $criteria->setLimit(self::CANDIDATE_LIMIT);

        $suggestions = [];
        $seen = [];
        $offset = 0;
        do {
            $criteria->setOffset($offset);
            $page = $this->products->search($criteria, $context)->getEntities();
            foreach ($page as $product) {
                if (!$product instanceof SalesChannelProductEntity) {
                    continue;
                }
                $name = trim((string) ($product->getTranslated()['name'] ?? $product->getName()));
                $group = $product->getDisplayGroup();
                $family = $product->getParentId() ?? $product->getId();
                if ($name === '' || isset($seen['name:' . $name]) || isset($seen['family:' . $family])
                    || ($group !== null && $group !== '' && isset($seen['group:' . $group]))) {
                    continue;
                }
                $price = $product->getCalculatedPrice();
                foreach ($product->getCalculatedPrices() as $tier) {
                    $price = $tier;
                    if (($product->getMinPurchase() ?? 1) <= $tier->getQuantity()) {
                        break;
                    }
                }
                $unitPrice = $price->getUnitPrice();
                if ($unitPrice <= 0) {
                    continue;
                }
                $seen['name:' . $name] = true;
                $seen['family:' . $family] = true;
                if ($group !== null && $group !== '') {
                    $seen['group:' . $group] = true;
                }
                $suggestions[] = [
                    'id' => $product->getId(),
                    'name' => $name,
                    'cover' => self::coverUrl($product),
                    'price' => $unitPrice,
                ];
                if (\count($suggestions) === 3) {
                    return $suggestions;
                }
            }
            $offset += self::CANDIDATE_LIMIT;
        } while (\count($page) === self::CANDIDATE_LIMIT && $offset < self::MAX_PAGES * self::CANDIDATE_LIMIT);

        return \count($suggestions) >= 2 ? $suggestions : [];
    }

    private static function coverUrl(ProductEntity $product): ?string
    {
        $thumbnails = $product->getCover()?->getMedia()?->getThumbnails() ?? [];
        $urls = [];
        foreach ($thumbnails as $thumbnail) {
            $url = $thumbnail->getUrl();
            if (\is_string($url) && $url !== '') {
                $urls[$thumbnail->getWidth()] = $url;
            }
        }
        ksort($urls);
        foreach ($urls as $width => $url) {
            if ($width >= self::MIN_THUMBNAIL_WIDTH) {
                return $url;
            }
        }

        return $urls[array_key_last($urls)] ?? null;
    }
}
