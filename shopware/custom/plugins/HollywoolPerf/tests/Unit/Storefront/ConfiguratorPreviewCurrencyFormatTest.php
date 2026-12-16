<?php declare(strict_types=1);

namespace Hollywool\Perf\Test\Unit\Storefront;

use Hollywool\Perf\Storefront\Twig\ConfiguratorPreviewTwigExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopware\Core\System\Locale\LanguageLocaleCodeProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\PriceCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\ReferencePrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\Currency\CurrencyFormatter;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Page\Product\ProductPage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The instant preview JSON must format money exactly like the storefront
 * `currency` Twig filter: through CurrencyFormatter with the sales channel's
 * currency ISO code and language id, on every storefront language.
 */
class ConfiguratorPreviewCurrencyFormatTest extends TestCase
{
    private static string $lastLanguageId = '';

    /** @return array<string, array{string, string, string, string, string}> locale => [8.50, 17.00, 11.00, 22.00] */
    public static function localeShapeProvider(): array
    {
        return [
            'en-GB' => ['en-GB', '€8.50', '€17.00', '€11.00', '€22.00'],
            'de-DE' => ['de-DE', '8,50 €', '17,00 €', '11,00 €', '22,00 €'],
            'fr-FR' => ['fr-FR', '8,50 €', '17,00 €', '11,00 €', '22,00 €'],
            'ru-RU' => ['ru-RU', '8,50 €', '17,00 €', '11,00 €', '22,00 €'],
        ];
    }

    #[DataProvider('localeShapeProvider')]
    public function test_payload_prices_follow_context_language_and_currency(
        string $languageId,
        string $unitA,
        string $refA,
        string $unitB,
        string $refB
    ): void {
        $extension = $this->buildExtension();
        $page = new ProductPage();
        $page->addExtension('hollywoolConfiguratorPreviewByCombination', new ArrayEntity([
            'byCombinationKey' => [
                'a|small' => $this->buildVariant(8.5, 17.0),
                'b|large' => $this->buildVariant(11.0, 22.0),
            ],
        ]));

        $json = $extension->previewMapJson($page, $this->buildContext($languageId));
        $map = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame($languageId, self::$lastLanguageId, 'formatter must receive the context language id');
        static::assertSame($unitA, preg_replace('/\\s+/u', ' ', $map['a|small']['price']));
        static::assertSame($refA . ' / 1 kg', preg_replace('/\\s+/u', ' ', $map['a|small']['referencePrice']));
        static::assertSame($unitB, preg_replace('/\\s+/u', ' ', $map['b|large']['price']));
        static::assertSame($refB . ' / 1 kg', preg_replace('/\\s+/u', ' ', $map['b|large']['referencePrice']));
    }

    public function test_payload_path_has_no_manual_currency_formatting(): void
    {
        $source = file_get_contents(__DIR__ . '/../../../src/Storefront/Twig/ConfiguratorPreviewTwigExtension.php');
        static::assertIsString($source);
        $source = implode('', array_map(static fn ($token) => \is_array($token)
            ? (\in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1])
            : $token, token_get_all($source)));
        static::assertStringNotContainsString('number_format', $source);
        static::assertStringNotContainsString("'€ '", $source);
        static::assertStringContainsString('formatCurrencyByLanguage', $source);
    }

    /**
     * Execute the real CurrencyFormatter using only a locale-provider test double.
     */
    private function buildExtension(): ConfiguratorPreviewTwigExtension
    {
        // Execute Shopware's formatter; mock only the language lookup boundary.
        $provider = $this->createMock(LanguageLocaleCodeProvider::class);
        $provider->method('getLocaleForLanguageId')
            ->willReturnCallback(static function (string $languageId): string {
                self::$lastLanguageId = $languageId;
                return $languageId;
            });
        $formatter = new CurrencyFormatter($provider);

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $key): string => $key);

        return new ConfiguratorPreviewTwigExtension($translator, $formatter);
    }

    public function test_non_default_currency_and_harness_match_native_icu(): void
    {
        foreach (['en-GB', 'de-DE', 'fr-FR', 'ru-RU'] as $locale) {
            foreach (['EUR', 'USD', 'JPY'] as $iso) {
                $context = $this->buildContext($locale, $iso);
                $page = new ProductPage();
                $page->addExtension('hollywoolConfiguratorPreviewByCombination', new ArrayEntity([
                    'byCombinationKey' => ['b|large' => $this->buildVariant(1234.5, 2469.0)],
                ]));
                $map = json_decode($this->buildExtension()->previewMapJson($page, $context), true, 512, \JSON_THROW_ON_ERROR);
                $icu = new \NumberFormatter($locale, \NumberFormatter::CURRENCY);
                $icu->setAttribute(\NumberFormatter::FRACTION_DIGITS, 2);
                static::assertSame($icu->formatCurrency(1234.5, $iso), $map['b|large']['price']);
                static::assertSame($icu->formatCurrency(2469.0, $iso) . ' / 1 kg', $map['b|large']['referencePrice']);
            }
            // Independently check the lightweight browser harness against ICU.
            foreach ([8.5, 9.0, 11.0, 1234.5, 2469.0] as $price) {
                $icu = new \NumberFormatter($locale, \NumberFormatter::CURRENCY);
                $expected = preg_replace('/\\s+/u', ' ', $icu->formatCurrency($price, 'EUR'));
                static::assertSame($expected, \HwPdpRender\HwCurrency::format($price, $locale));
            }
        }
    }

    private function buildContext(string $languageId, string $iso = 'EUR'): SalesChannelContext
    {
        $context = $this->createMock(Context::class);
        $context->method('getLanguageId')->willReturn($languageId);
        $context->method('getRounding')->willReturn(new CashRoundingConfig(2, 0.01, true));

        $currency = new CurrencyEntity();
        $currency->setIsoCode($iso);

        $channelContext = $this->createMock(SalesChannelContext::class);
        $channelContext->method('getContext')->willReturn($context);
        $channelContext->method('getCurrency')->willReturn($currency);

        return $channelContext;
    }

    private function buildVariant(float $unit, float $reference): SalesChannelProductEntity
    {
        $referencePrice = new ReferencePrice($reference, 0.05, 1.0, 'kg');
        $price = new CalculatedPrice($unit, $unit, new CalculatedTaxCollection([]), new TaxRuleCollection([]), 1, $referencePrice);

        $variant = $this->createMock(SalesChannelProductEntity::class);
        $variant->method('getTranslated')->willReturn(['name' => 'Color B']);
        $variant->method('getName')->willReturn('Color B');
        $variant->method('getCalculatedPrice')->willReturn($price);
        $variant->method('getCalculatedPrices')->willReturn(new PriceCollection([]));
        $variant->method('getAvailableStock')->willReturn(3);
        $variant->method('getStock')->willReturn(3);

        return $variant;
    }
}
