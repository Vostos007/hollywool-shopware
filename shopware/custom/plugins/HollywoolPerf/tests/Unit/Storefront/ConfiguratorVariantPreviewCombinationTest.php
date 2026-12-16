<?php declare(strict_types=1);

namespace Hollywool\Perf\Test\Unit\Storefront;

use Hollywool\Perf\Storefront\Subscriber\ConfiguratorVariantPreviewSubscriber;
use PHPUnit\Framework\TestCase;

class ConfiguratorVariantPreviewCombinationTest extends TestCase
{
    public function test_combination_key_sorts_and_deduplicates_option_ids(): void
    {
        $this->assertSame('a|b|c', ConfiguratorVariantPreviewSubscriber::combinationKey(['c', 'a', 'b', 'a']));
    }

    public function test_four_variant_combinations_map_to_distinct_keys(): void
    {
        $variants = [
            ['red-small', ['red', 'small']],
            ['red-large', ['red', 'large']],
            ['blue-small', ['blue', 'small']],
            ['blue-large', ['blue', 'large']],
        ];

        $byCombinationKey = [];
        foreach ($variants as [$variantId, $optionIds]) {
            $byCombinationKey[ConfiguratorVariantPreviewSubscriber::combinationKey($optionIds)] = $variantId;
        }

        $this->assertSame('red-small', $byCombinationKey['red|small']);
        $this->assertSame('red-large', $byCombinationKey['large|red']);
        $this->assertSame('blue-small', $byCombinationKey['blue|small']);
        $this->assertSame('blue-large', $byCombinationKey['blue|large']);
        $this->assertCount(4, $byCombinationKey);
    }

    public function test_red_with_small_selected_does_not_point_to_red_large(): void
    {
        $byCombinationKey = [];
        foreach (
            [
                ['red-small', ['red', 'small']],
                ['red-large', ['red', 'large']],
                ['blue-small', ['blue', 'small']],
                ['blue-large', ['blue', 'large']],
            ] as [$variantId, $optionIds]
        ) {
            $byCombinationKey[ConfiguratorVariantPreviewSubscriber::combinationKey($optionIds)] = $variantId;
        }

        $selectedSmall = ConfiguratorVariantPreviewSubscriber::combinationKey(['small', 'red']);
        $this->assertSame('red-small', $byCombinationKey[$selectedSmall]);
        $this->assertNotSame('red-large', $byCombinationKey[$selectedSmall]);
    }
}
