<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Twig;

use Hollywool\Perf\Storefront\Specs\ProductSpecsBuilder;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class ProductSpecsTwigExtension extends AbstractExtension
{
    public function __construct(private readonly ProductSpecsBuilder $builder)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('hollywool_product_specs', [$this, 'buildSpecs']),
            new TwigFunction('hollywool_property_group_order', [self::class, 'groupOrder']),
        ];
    }

    /**
     * Group id -> tab order, shared with the spec strip so the tab and the
     * buy-widget agree on every locale (plan C; ids, never translated names).
     *
     * @return array<string, int>
     */
    public static function groupOrder(): array
    {
        return ProductSpecsBuilder::groupOrderTable();
    }

    /**
     * @return list<array{slot: string, label: string, values: list<string>, order: int, tokens?: list<array{class: string, text: string}|null>}>
     */
    public function buildSpecs(mixed $product): array
    {
        if (!\is_object($product)) {
            return [];
        }

        $properties = $this->call($product, 'getProperties');
        if (!is_iterable($properties)) {
            return [];
        }

        $rows = [];
        foreach ($properties as $option) {
            if (!\is_object($option)) {
                continue;
            }

            $group = $this->call($option, 'getGroup');
            if (!\is_object($group)) {
                continue;
            }

            $groupId = $this->call($group, 'getId');
            $groupId = \is_string($groupId) ? strtolower(trim($groupId)) : '';
            $groupName = $this->entityName($group);
            $value = $this->entityName($option);
            if (($groupId === '' && $groupName === '') || $value === '') {
                continue;
            }

            $rows[] = [
                'groupId' => $groupId,
                'optionId' => \is_string($this->call($option, 'getId'))
                    ? strtolower(trim($this->call($option, 'getId')))
                    : '',
                'group' => $groupName,
                'value' => $value,
            ];
        }

        return $this->builder->buildFromRows($rows);
    }

    private function entityName(object $entity): string
    {
        $translated = $this->call($entity, 'getTranslated');
        if (\is_array($translated) && isset($translated['name']) && \is_string($translated['name'])) {
            return trim($translated['name']);
        }

        $name = $this->call($entity, 'getName');

        return \is_string($name) ? trim($name) : '';
    }

    private function call(object $object, string $method): mixed
    {
        return method_exists($object, $method) ? $object->{$method}() : null;
    }
}
