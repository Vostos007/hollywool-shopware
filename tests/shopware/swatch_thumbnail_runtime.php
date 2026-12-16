<?php declare(strict_types=1);
namespace Twig\Extension { class AbstractExtension {} }
namespace Doctrine\DBAL { class Connection {} }
namespace Shopware\Core\System\SystemConfig { class SystemConfigService {} }
namespace Hollywool\Perf\Storefront\Locale { class LocaleSurfacePolicy {} }
namespace Symfony\Component\EventDispatcher { interface EventSubscriberInterface {} }
namespace Shopware\Core\Framework\DataAbstractionLayer\Search {
    class Criteria {
        public array $associations = [];
        public ?int $limit = null;
        public function getAssociation(string $path): self {
            return $this->associations[$path] ??= new self();
        }
        public function addAssociation(string $path): void { $this->getAssociation($path); }
        public function setLimit(?int $limit): void { $this->limit = $limit; }
        public function addFilter(object $filter): void {}
        public function addSorting(object $sorting): void {}
        public function resetSorting(): void {}
    }
}
namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Filter {
    class EqualsFilter { public function __construct(string $field, mixed $value) {} }
}
namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting {
    class FieldSorting {
        public const ASCENDING = 'ASC';
        public const DESCENDING = 'DESC';
        public function __construct(string $field, string $direction) {}
    }
}
namespace Shopware\Core\Content\Product\Events {
    class ProductSliderStaticCriteriaEvent {
        public function __construct(public \Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria $criteria) {}
    }
    class ProductSuggestCriteriaEvent extends ProductSliderStaticCriteriaEvent {
        public function getCriteria(): \Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria {
            return $this->criteria;
        }
    }
}
namespace {
use Doctrine\DBAL\Connection;
use Hollywool\Perf\Storefront\Locale\LocaleSurfacePolicy;
use Hollywool\Perf\Storefront\ProductCard\ProductCardVariantPresenter;
use Hollywool\Perf\Storefront\Subscriber\ProductCardCriteriaSubscriber;
use Shopware\Core\Content\Product\Events\ProductSliderStaticCriteriaEvent;
use Shopware\Core\Content\Product\Events\ProductSuggestCriteriaEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Hollywool\Perf\Storefront\Twig\ProductCardTwigExtension;
use Shopware\Core\System\SystemConfig\SystemConfigService;

$storefront = __DIR__.'/../../shopware/custom/plugins/HollywoolPerf/src/Storefront';
require $storefront.'/ProductCard/ProductCardVariantPresenter.php';
require $storefront.'/ProductCard/RestockBadgeWindow.php';
require $storefront.'/Twig/ProductCardTwigExtension.php';
require $storefront.'/Subscriber/ProductCardCriteriaSubscriber.php';

class SwatchMedia {
    public function __construct(private array $thumbnails, private string $url = 'original.jpg') {}
    public function getUrl(): string { return $this->url; }
    public function getThumbnails(): array { return $this->thumbnails; }
}
class SwatchThumbnail {
    public function __construct(private int $width, private int $height, private string $url) {}
    public function getWidth(): int { return $this->width; }
    public function getHeight(): int { return $this->height; }
    public function getUrl(): string { return $this->url; }
}
$presenter = new ProductCardVariantPresenter();
$media = new SwatchMedia([
    new SwatchThumbnail(800, 800, '800.jpg'),
    new SwatchThumbnail(160, 160, '160.jpg'),
    new SwatchThumbnail(64, 64, '64.jpg'),
    new SwatchThumbnail(280, 280, '280.jpg'),
]);
$cases = [
    'responsive-sorted' => [$media, '160.jpg 160w, 280.jpg 280w, 800.jpg 800w'],
    'missing-thumbnails' => [new SwatchMedia([]), ''],
    'undersized' => [new SwatchMedia([new SwatchThumbnail(64, 64, '64.jpg')]), ''],
    'portrait-too-narrow' => [new SwatchMedia([
        new SwatchThumbnail(200, 50, 'bad.jpg'),
        new SwatchThumbnail(280, 280, 'good.jpg'),
    ]), 'good.jpg 280w'],
    'empty-url' => [new SwatchMedia([
        new SwatchThumbnail(160, 160, ''),
        new SwatchThumbnail(280, 280, 'good.jpg'),
    ]), 'good.jpg 280w'],
    'empty-original' => [new SwatchMedia([new SwatchThumbnail(160, 160, 'wrong.jpg')], ''), ''],
    'duplicate-width' => [new SwatchMedia([
        new SwatchThumbnail(160, 160, 'same.jpg'),
        new SwatchThumbnail(160, 160, 'same.jpg'),
    ]), 'same.jpg 160w'],
    'absent-media' => [null, ''],
];
foreach ($cases as $name => [$media, $expected]) {
    $actual = $presenter->mediaSwatchSrcset($media);
    if ($actual !== $expected) {
        throw new RuntimeException("$name: expected [$expected], got [$actual]");
    }
}

$twig = new ProductCardTwigExtension(new Connection(), new SystemConfigService(), new LocaleSurfacePolicy());
$extractSwatches = new ReflectionMethod($twig, 'extractSwatches');
$cardCases = [
    'card-threshold' => [
        new SwatchMedia([
            new SwatchThumbnail(43, 44, 'too-narrow.jpg'),
            new SwatchThumbnail(45, 43, 'too-short.jpg'),
            new SwatchThumbnail(44, 44, '44.jpg'),
        ], 'option.jpg'),
        '44.jpg 44w',
    ],
    'card-without-thumbnails' => [new SwatchMedia([], 'option.jpg'), ''],
];
foreach ($cardCases as $name => [$media, $expected]) {
    $child = new class($media) {
        public function __construct(private SwatchMedia $media) {}
        public function getCover(): mixed { return null; }
        public function getOptions(): array {
            return [new class($this->media) {
                public function __construct(private SwatchMedia $media) {}
                public function getMedia(): SwatchMedia { return $this->media; }
            }];
        }
    };
    $parent = new class($child) {
        public function __construct(private object $child) {}
        public function getChildren(): array { return [$this->child]; }
    };
    $swatches = $extractSwatches->invoke($twig, $parent);
    if (count($swatches) !== 1 || $swatches[0]['image'] !== 'option.jpg'
        || $swatches[0]['swatchSrcset'] !== $expected) {
        throw new RuntimeException("$name: unexpected swatch payload");
    }
}
$subscriber = (new ReflectionClass(ProductCardCriteriaSubscriber::class))->newInstanceWithoutConstructor();
$slider = new ProductSliderStaticCriteriaEvent(new Criteria());
$suggest = new ProductSuggestCriteriaEvent(new Criteria());
$subscriber->addSliderCardAssociations($slider);
$subscriber->addSuggestCardAssociations($suggest);
$sliderChildren = $slider->criteria->getAssociation('children');
$suggestChildren = $suggest->criteria->getAssociation('children');
if ($sliderChildren->limit !== null || $suggestChildren->limit !== 8) {
    throw new RuntimeException('Unexpected slider or suggest child limit');
}
foreach (['cover.media', 'options.media'] as $path) {
    if (!isset($sliderChildren->associations[$path])
        || isset($sliderChildren->associations[$path.'.thumbnails'])
        || !isset($suggestChildren->associations[$path.'.thumbnails'])) {
        throw new RuntimeException("Unexpected slider or suggest media association for $path");
    }
}
echo "Slider and suggest criteria passed\n";
echo (count($cases) + count($cardCases))." cases passed\n";
}
