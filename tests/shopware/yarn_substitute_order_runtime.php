<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product {
    class ProductEntity
    {
        public function __construct(private string $number, private array $fields) {}
        public function getProductNumber(): string { return $this->number; }
        public function getCustomFields(): array { return $this->fields; }
        public function getTranslated(): array { return []; }
        public function getName(): string { return $this->number; }
        public function getId(): string { return $this->number; }
        public function getParentId(): ?string { return null; }
    }
    class ProductCollection extends \ArrayObject {}
}

namespace {
    require dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/YarnSubstituteMatcher.php';
    use Hollywool\Perf\Storefront\YarnSubstitute\YarnSubstituteMatcher;
    use Shopware\Core\Content\Product\ProductEntity;
    use Shopware\Core\Content\Product\ProductCollection;

    // Stub only loading: sorting/merging is the real public findSubstitutes path.
    class OfflineMatcher extends YarnSubstituteMatcher
    {
        public array $tiers;
        public function __construct() {}
        protected function findTiers(ProductEntity $source, int $limit, bool $combinedLimit): array { return $this->tiers; }
        public function loadSpecsFromPropertyGroups(string $id): array { return []; }
    }
    $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $matcher = new OfflineMatcher();
    $matcher->tiers = ['exact' => new ProductCollection(), 'close' => new ProductCollection()];
    foreach ($input['candidates'] as $row) {
        $matcher->tiers[$row['tier']][] = new ProductEntity($row['number'], $row['fields']);
    }
    $result = $matcher->findSubstitutes(new ProductEntity('source', $input['source']));
    echo json_encode(array_map(static fn($entity) => $entity->getProductNumber(), $result->getArrayCopy()), JSON_THROW_ON_ERROR);
}
