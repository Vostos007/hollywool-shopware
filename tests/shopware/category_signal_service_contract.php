<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Struct { class Struct {} }
namespace Shopware\Core\Content\Category {
    class CategoryEntity {
        public function getId(): string { return 'category'; }
        public function getTranslated(): array { return ['name' => 'Yarn', 'description' => '<p>Soft yarn</p>']; }
    }
}
namespace Shopware\Core\System\SalesChannel\Entity {
    class SalesChannelRepository { public function search(...$args): array { return []; } }
}
namespace Shopware\Core\System\SalesChannel { class SalesChannelContext {} }
namespace Shopware\Core\Framework\DataAbstractionLayer\Search {
    class Criteria {
        public function addFilter(...$args): self { return $this; }
        public function setLimit(...$args): self { return $this; }
    }
}
namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Filter {
    class EqualsFilter { public function __construct(...$args) {} }
    class EqualsAnyFilter { public function __construct(...$args) {} }
}
namespace Symfony\Contracts\Translation { interface TranslatorInterface { public function trans(string $id, array $parameters = []): string; } }
namespace {
    require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/CategorySignal/CategorySignalStruct.php';
    require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/CategorySignal/CategorySignalService.php';

    $translator = new class implements \Symfony\Contracts\Translation\TranslatorInterface {
        public function trans(string $id, array $parameters = []): string { return $id; }
    };
    $service = new \Hollywool\Perf\Storefront\CategorySignal\CategorySignalService(
        new \Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository(), $translator
    );
    $manual = ['mode' => 'manual', 'headline' => 'Special offer'];
    $config = match ($argv[1]) {
        'within' => $manual + ['validFrom' => '2000-01-01', 'validUntil' => '2100-01-01'],
        'before' => $manual + ['validFrom' => '2100-01-01'],
        'after' => $manual + ['validUntil' => '2000-01-01'],
        'empty' => ['mode' => 'manual', 'headline' => ' ', 'body' => ' '],
        'invalid-date' => $manual + ['validFrom' => 'invalid date !'],
        'seo' => ['mode' => 'seo_fallback'],
        'auto' => ['mode' => 'auto', 'autoSignals' => ['discounted_products']],
        default => throw new \InvalidArgumentException('Unknown scenario'),
    };
    $signal = $service->build(new \Shopware\Core\Content\Category\CategoryEntity(), new \Shopware\Core\System\SalesChannel\SalesChannelContext(), $config);
    echo json_encode(['visible' => $signal->isVisible(), 'source' => $signal->getSource(), 'headline' => $signal->getHeadline(), 'body' => $signal->getBody()], JSON_THROW_ON_ERROR);
}
