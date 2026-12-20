<?php declare(strict_types=1);

namespace Hollywool\Perf\Test\Unit\Storefront;

use Hollywool\Perf\Storefront\Subscriber\ProductGroupJsonLdSubscriber;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for ProductGroupJsonLdSubscriber::deriveVariesByPropertyNames.
 *
 * Covers the pure mapping from real Shopware option-group names to the
 * schema.org ProductGroup.variesBy properties, including the rule that a
 * single unmappable axis omits variesBy entirely.
 */
class ProductGroupVariesByTest extends TestCase
{
    public function test_color_group_maps_to_color(): void
    {
        $this->assertSame(['color'], ProductGroupJsonLdSubscriber::deriveVariesByPropertyNames(['Color']));
    }

    public function test_german_farbe_maps_to_color(): void
    {
        $this->assertSame(['color'], ProductGroupJsonLdSubscriber::deriveVariesByPropertyNames(['Farbe']));
    }

    public function test_french_couleur_maps_to_color(): void
    {
        $this->assertSame(['color'], ProductGroupJsonLdSubscriber::deriveVariesByPropertyNames(['Couleur']));
    }

    public function test_generic_option_group_maps_to_color(): void
    {
        $this->assertSame(['color'], ProductGroupJsonLdSubscriber::deriveVariesByPropertyNames(['Option']));
    }

    public function test_russian_color_maps_to_color(): void
    {
        $this->assertSame(['color'], ProductGroupJsonLdSubscriber::deriveVariesByPropertyNames(['Цвет']));
    }

    public function test_umlaut_size_group_maps_to_size(): void
    {
        // "Größe" folds to "groesse" and maps to size, not the false "color"
        // the previous hardcode published for every variant family.
        $this->assertSame(['size'], ProductGroupJsonLdSubscriber::deriveVariesByPropertyNames(['Größe']));
    }

    public function test_needle_size_maps_to_size(): void
    {
        $this->assertSame(['size'], ProductGroupJsonLdSubscriber::deriveVariesByPropertyNames(['Nadelstärke']));
    }

    public function test_multiple_mappable_groups_are_sorted(): void
    {
        $this->assertSame(
            ['color', 'size'],
            ProductGroupJsonLdSubscriber::deriveVariesByPropertyNames(['Größe', 'Farbe'])
        );
    }

    public function test_material_group_maps_to_material(): void
    {
        $this->assertSame(['material'], ProductGroupJsonLdSubscriber::deriveVariesByPropertyNames(['Material']));
    }

    public function test_unmappable_axis_omits_variesby_entirely(): void
    {
        // A family that varies by sales unit cannot be confidently labelled,
        // so variesBy is omitted rather than guessed.
        $this->assertSame([], ProductGroupJsonLdSubscriber::deriveVariesByPropertyNames(['Verkaufseinheit']));
    }

    public function test_one_unmappable_axis_among_mappable_omits_entirely(): void
    {
        $this->assertSame(
            [],
            ProductGroupJsonLdSubscriber::deriveVariesByPropertyNames(['Farbe', 'Verkaufseinheit'])
        );
    }

    public function test_empty_group_list_omits_variesby(): void
    {
        $this->assertSame([], ProductGroupJsonLdSubscriber::deriveVariesByPropertyNames([]));
    }

    public function test_blank_group_name_is_treated_as_unknowable(): void
    {
        $this->assertSame([], ProductGroupJsonLdSubscriber::deriveVariesByPropertyNames(['Farbe', '   ']));
    }
}
