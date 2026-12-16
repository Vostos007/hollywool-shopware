<?php declare(strict_types=1);

namespace Doctrine\DBAL {
    class ArrayParameterType { const BINARY = 116; }
    class Connection {
        public function fetchAllAssociative(string $sql, array $params = []): array {
            if (($params['languageId'] ?? null) !== \Shopware\Core\Defaults::LANGUAGE_SYSTEM || !str_contains($sql, 'pt.language_id = UNHEX(:languageId)')) {
                throw new \RuntimeException('Technical fallback must read system language only');
            }
            return [['custom_fields' => json_encode([
                'hollywool_yarn_specs_composition' => '100% Wool',
                'hollywool_yarn_specs_gauge_stitches_min_per_10cm' => 13,
                'hollywool_yarn_specs_gauge_stitches_max_per_10cm' => 14,
                'foreign_marketing' => 'must not leak',
            ])]];
        }
    }
}
namespace Shopware\Core { class Defaults { const LANGUAGE_SYSTEM = 'system'; const LIVE_VERSION = 'live'; } }
namespace Shopware\Core\Framework\Uuid {
    class Uuid { public static function fromHexToBytes(string $id): string { return $id; } }
}
namespace Shopware\Core\Content\Product {
    class ProductEntity {
        private array $fields = ['hollywool_yarn_specs_composition' => '100% laine', 'local_only' => 'kept'];
        public function getId(): string { return 'aa11'; }
        public function getParentId(): ?string { return null; }
        public function getCustomFields(): array { return $this->fields; }
        public function setCustomFields(array $fields): void { $this->fields = $fields; }
        public function getTranslated(): array { return []; }
        public function setTranslated(array $fields): void {}
    }
}
namespace Shopware\Core\Framework\DataAbstractionLayer { class EntityRepository {} }
namespace Shopware\Core\Framework\DataAbstractionLayer\Search { class Criteria { public function __construct(array $ids) {} } }
namespace Shopware\Core\System\SalesChannel {
    class SalesChannelContext {
        public function getContext(): object { return new class { public function getLanguageId(): string { return 'fr'; } }; }
    }
}
namespace Shopware\Core\System\SalesChannel\Entity {
    class SalesChannelRepository {
        public function search(object $criteria, object $context): object {
            return new class { public function first(): object { return new \Shopware\Core\Content\Product\ProductEntity(); } };
        }
    }
}
namespace Hollywool\Perf\Storefront\YarnSubstitute {
    class YarnGuideSourceResolver { public function resolveProductId(string $slug, string $language): string { return 'aa11'; } }
    class YarnSubstituteMatcher { public function loadSpecsFromPropertyGroups(string $id): array { return []; } }
}
namespace {
    require dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/YarnGuideSourceLoader.php';
    $loader = new \Hollywool\Perf\Storefront\YarnSubstitute\YarnGuideSourceLoader(
        new \Doctrine\DBAL\Connection(), new \Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository(),
        new \Hollywool\Perf\Storefront\YarnSubstitute\YarnSubstituteMatcher(),
        new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository(),
        new \Hollywool\Perf\Storefront\YarnSubstitute\YarnGuideSourceResolver(),
    );
    echo json_encode($loader->load('lopi-lafosslopi', new \Shopware\Core\System\SalesChannel\SalesChannelContext())->getCustomFields());
}
