<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\PartialEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Storefront\Page\Product\ProductPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Read-only PDP extension: map each variant combination (sorted option ids) to the
 * SalesChannel variant entity so Twig/JS can show Shopware-calculated price and
 * stock preview without recomputing prices or stock levels.
 */
class ConfiguratorVariantPreviewSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            ProductPageLoadedEvent::class => ['onProductPageLoaded', -10],
        ];
    }

    public function onProductPageLoaded(ProductPageLoadedEvent $event): void
    {
        $extension = $event->getPage()->getExtension('hollywoolProductGroupVariants');
        if (!$extension instanceof ArrayEntity) {
            return;
        }

        /** @var array<string, SalesChannelProductEntity>|list<SalesChannelProductEntity> $elements */
        $elements = $extension->get('elements');
        if (!\is_array($elements) || $elements === []) {
            return;
        }

        $byCombinationKey = [];
        $ambiguousCombinations = [];
        foreach ($elements as $variant) {
            $optionIds = [];
            if ($variant instanceof SalesChannelProductEntity) {
                foreach ($variant->getOptions() ?? [] as $option) {
                    $optionIds[] = $option->getId();
                }
            } elseif ($variant instanceof PartialEntity) {
                // Light variant read (ProductGroupJsonLdSubscriber::addFields)
                // yields PartialEntity without typed getters.
                foreach ($variant->get('options') ?? [] as $option) {
                    $optionIds[] = $option->get('id');
                }
            } else {
                continue;
            }

            if ($optionIds === []) {
                continue;
            }

            $key = self::combinationKey($optionIds);
            if (isset($byCombinationKey[$key])) {
                $ambiguousCombinations[$key] = true;
            }
            $byCombinationKey[$key] = $variant;
        }

        if ($byCombinationKey === []) {
            return;
        }

        $event->getPage()->addExtension('hollywoolConfiguratorPreviewByCombination', new ArrayEntity([
            'byCombinationKey' => $byCombinationKey,
            'ambiguousCombinations' => $ambiguousCombinations,
        ]));
    }

    /**
     * @param list<string> $optionIds
     */
    public static function combinationKey(array $optionIds): string
    {
        $ids = array_values(array_unique(array_filter($optionIds, static fn ($id) => \is_string($id) && $id !== '')));
        sort($ids);

        return implode('|', $ids);
    }
}
