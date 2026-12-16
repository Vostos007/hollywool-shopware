<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\CategorySignal;

use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Content\Cms\DataResolver\CriteriaCollection;
use Shopware\Core\Content\Cms\DataResolver\Element\AbstractCmsElementResolver;
use Shopware\Core\Content\Cms\DataResolver\Element\ElementDataCollection;
use Shopware\Core\Content\Cms\DataResolver\ResolverContext\ResolverContext;

class CategorySignalCmsElementResolver extends AbstractCmsElementResolver
{
    public function __construct(
        private readonly CategorySignalService $categorySignalService,
    ) {
    }

    public function getType(): string
    {
        return 'hollywool-category-signal';
    }

    public function collect(CmsSlotEntity $slot, ResolverContext $resolverContext): ?CriteriaCollection
    {
        return null;
    }

    public function enrich(CmsSlotEntity $slot, ResolverContext $resolverContext, ElementDataCollection $result): void
    {
        $category = $resolverContext->getEntity();
        if (!$category instanceof CategoryEntity) {
            return;
        }

        $slot->setData(
            $this->categorySignalService->build(
                $category,
                $resolverContext->getSalesChannelContext(),
                $this->slotConfig($slot) + [
                    '_currentPath' => ['source' => 'static', 'value' => $resolverContext->getRequest()->getPathInfo()],
                ],
            )
        );
    }

    /**
     * @return array<string, array{source?: string, value?: mixed}>
     */
    private function slotConfig(CmsSlotEntity $slot): array
    {
        $fieldConfig = $slot->getFieldConfig();
        if ($fieldConfig === null) {
            return [];
        }

        $config = [];
        foreach ($fieldConfig->getElements() as $key => $element) {
            $config[$key] = [
                'source' => $element->getSource(),
                'value' => $element->getValue(),
            ];
        }

        return $config;
    }
}
