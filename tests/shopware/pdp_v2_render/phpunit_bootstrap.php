<?php declare(strict_types=1);

// Only infrastructure/data objects are stubbed. CurrencyFormatter and its
// NumberFormatter subclass are verbatim Shopware v6.7.12.1 sources (MIT).
namespace Symfony\Contracts\Service {
    interface ResetInterface { public function reset(): void; }
}
namespace Shopware\Core\System\Locale {
    class LanguageLocaleCodeProvider {
        public function getLocaleForLanguageId(string $languageId): string { return $languageId; }
    }
}
namespace Shopware\Core\System\Locale\Util {
    class LocaleHelper {
        // Tests supply four known valid locales; invalid-locale handling is
        // outside this currency/preview contract.
        public static function isLocale(string $locale): bool {
            return in_array($locale, ['en-GB', 'de-DE', 'fr-FR', 'ru-RU'], true);
        }
    }
}
namespace {
    if (!extension_loaded('intl')) {
        throw new \RuntimeException('Currency contract requires PHP ext-intl');
    }
    require_once __DIR__ . '/shopware_number_formatter.php';
    require_once __DIR__ . '/shopware_currency_formatter.php';
    require_once __DIR__ . '/autoload_twig.php';
    require_once __DIR__ . '/hw_twig.php';
    require_once __DIR__ . '/php_stubs.php';
    require_once dirname(__DIR__, 3) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/ProductCard/ProductCardVariantPresenter.php';
    require_once dirname(__DIR__, 3) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/Twig/ConfiguratorPreviewTwigExtension.php';
}
