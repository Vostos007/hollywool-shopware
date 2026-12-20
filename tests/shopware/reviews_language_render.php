<?php declare(strict_types=1);

/**
 * Render gate for reviews-language-1003: renders the REAL plugin -> core
 * review.html.twig chain (HwLoader, vendored Shopware 6.7.12.1 views) for a
 * fixture where one review exists in four languages. Prints a JSON payload of
 * the rendered variants; the pytest side asserts the per-language contract.
 *
 * Usage: php reviews_language_render.php   (exit 0 = every variant rendered)
 */

namespace HwReviewsRender;

use HwPdpRender\HwExtensions;
use HwPdpRender\HwLoader;
use HwPdpRender\HwTranslations;
use Twig\Environment;

require_once __DIR__ . '/pdp_v2_render/autoload_twig.php';
require_once __DIR__ . '/pdp_v2_render/hw_twig.php';

final class HwReviewResult implements \IteratorAggregate
{
    /**
     * @param list<array<string, mixed>> $items
     * @param list<array<string, mixed>> $matrixRows
     */
    public function __construct(
        private array $items,
        private int $total,
        private int $totalReviewsInCurrentLanguage,
        private array $matrixRows,
        private string $locale,
    ) {}

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->items);
    }

    public function getTotal(): int
    {
        return $this->total;
    }

    public function getPage(): int
    {
        return 1;
    }

    public function getTotalReviewsInCurrentLanguage(): int
    {
        return $this->totalReviewsInCurrentLanguage;
    }

    public function getProductId(): string
    {
        return 'prod-loch-lomond';
    }

    public function getParentId(): ?string
    {
        return 'prod-loch-lomond';
    }

    public function getCustomerReview(): ?object
    {
        return null;
    }

    public function getCriteria(): array
    {
        return ['sorting' => [['field' => 'createdAt']]];
    }

    public function getMatrix(): array
    {
        $total = array_sum(array_column($this->matrixRows, 'count'));

        return [
            'maxPoints' => 5,
            'totalReviewCount' => $total,
            'averageRating' => $total > 0 ? 5.0 : 0.0,
            'matrix' => $this->matrixRows,
        ];
    }

    public function getLocale(): string
    {
        return $this->locale;
    }
}

final class HwAppRequest
{
    public bool $xmlHttpRequest = false;

    public function __construct(private array $data = []) {}

    public function get(string $key): ?string
    {
        return $this->data[$key] ?? null;
    }
}

final class HwApp
{
    public function __construct(public readonly object $request) {}
}

$root = dirname(__DIR__, 2);
$pluginViews = $root . '/shopware/custom/plugins/HollywoolPerf/src/Resources/views';
$coreViews = __DIR__ . '/pdp_v2_render/core_views';

/**
 * One review, four languages - the live state the fuse answers: the same
 * opinion imported once per storefront language (de original, en/fr/ru
 * translations), five stars each.
 *
 * @return list<array<string, mixed>>
 */
$fourLanguageReviews = static function (array $texts): array {
    $reviews = [];
    foreach ($texts as $code => $text) {
        $reviews[] = [
            'id' => 'review-' . $code,
            'createdAt' => '2026-09-15T10:00:00+00:00',
            'points' => 5,
            'title' => 'Review ' . strtoupper($code),
            'content' => $text,
            'externalUser' => 'Knitter ' . strtoupper($code),
            'comment' => null,
            'language' => ['translationCode' => ['code' => $code]],
        ];
    }

    return $reviews;
};

$matrixFor = static function (int $count): array {
    return $count > 0 ? [['points' => 5, 'count' => $count, 'percent' => 100.0]] : [];
};

$render = static function (string $locale, string $appLanguage, HwReviewResult $result) use ($pluginViews, $coreViews): string {
    $translations = new HwTranslations([
        $pluginViews . '/../snippet/storefront.' . $locale . '.json',
        __DIR__ . '/pdp_v2_render/core_snippets/storefront.' . ($locale === 'de-DE' ? 'de' : 'en') . '.json',
        __DIR__ . '/pdp_v2_render/core_snippets/storefront.en.json',
    ]);

    $environment = new Environment(new HwLoader($pluginViews, $coreViews), [
        'cache' => false,
        'strict_variables' => false,
        'autoescape' => 'html',
    ]);
    $environment->addExtension(new HwExtensions($translations, ['localeCode' => $locale]));
    HwExtensions::$environment = $environment;

    return $environment->render(
        '@HwChain/storefront/component/review/review.html.twig',
        [
            'reviews' => $result,
            'context' => ['customer' => null],
            'app' => new HwApp(new HwAppRequest(['language' => $appLanguage])),
            'redirectTo' => null,
            'ratingSuccess' => null,
        ]
    );
};

$texts = [
    'de-DE' => 'Seidiges Garn, verarbeitet sich wunderbar - deutsche Fassung.',
    'en-GB' => 'Silky yarn, works up beautifully - English version.',
    'fr-FR' => 'Fil soyeux, tres agreable a tricoter - version francaise.',
    'ru-RU' => 'Шёлковистая пряжа, вяжется прекрасно - русская версия.',
];

$payload = [];

// 1. Fuse active (the new default): page language de, only the de review
//    loaded by the platform, matrix rebuilt per language.
$payload['de_fused'] = $render(
    'de-DE',
    'filter-language',
    new HwReviewResult(
        [$fourLanguageReviews($texts)[0]],
        1,
        1,
        $matrixFor(1),
        'de-DE'
    )
);

// 2. Fuse active on ru: only the ru review.
$payload['ru_fused'] = $render(
    'ru-RU',
    'filter-language',
    new HwReviewResult(
        [$fourLanguageReviews($texts)[3]],
        1,
        1,
        $matrixFor(1),
        'ru-RU'
    )
);

// 3. Buyer's explicit "all languages": the platform loads every translation.
$payload['all_explicit'] = $render(
    'de-DE',
    'all',
    new HwReviewResult(
        $fourLanguageReviews($texts),
        4,
        1,
        $matrixFor(4),
        'de-DE'
    )
);

// 4. The live data shape: the imported reviews carry no rating points, so the
//    matrix is empty and the aside must headline the plain count, not
//    "8 von 0 Bewertungen".
$unratedDe = static function () use ($texts): array {
    $reviews = [];
    foreach (range(1, 8) as $i) {
        $reviews[] = [
            'id' => 'review-unrated-' . $i,
            'createdAt' => '2026-09-15T10:0' . ($i % 10) . ':00+00:00',
            'points' => null,
            'title' => 'Review DE ' . $i,
            'content' => $texts['de-DE'] . ' (' . $i . ')',
            'externalUser' => 'Knitter ' . $i,
            'comment' => null,
            'language' => ['translationCode' => ['code' => 'de']],
        ];
    }

    return $reviews;
};

$payload['de_unrated'] = $render(
    'de-DE',
    'filter-language',
    new HwReviewResult(
        $unratedDe(),
        8,
        8,
        [],
        'de-DE'
    )
);

file_put_contents('php://stdout', json_encode($payload, JSON_THROW_ON_ERROR) . "\n");
