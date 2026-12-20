<?php declare(strict_types=1);

// Independent native ICU verification of BOTH lightweight renderer helpers.
require_once __DIR__ . '/autoload_twig.php';
require_once __DIR__ . '/php_stubs.php';
require_once __DIR__ . '/hw_twig.php';
if (!extension_loaded('intl')) {
    throw new RuntimeException('Currency parity contract requires PHP ext-intl');
}
$checks = 0;
foreach (['en-GB', 'de-DE', 'fr-FR', 'ru-RU'] as $locale) {
    $icu = new NumberFormatter($locale, NumberFormatter::CURRENCY);
    foreach ([8.5, 9.0, 11.0, 1234.5, 2469.0] as $amount) {
        $expected = preg_replace('/\s+/u', ' ', $icu->formatCurrency($amount, 'EUR'));
        $preview = (new Shopware\Core\System\Currency\CurrencyFormatter())->formatCurrencyByLanguage($amount, 'EUR', $locale);
        $twig = HwPdpRender\HwCurrency::format($amount, $locale);
        if ($expected !== $preview || $expected !== $twig) {
            throw new RuntimeException(json_encode(compact('locale', 'amount', 'expected', 'preview', 'twig'), JSON_UNESCAPED_UNICODE));
        }
        ++$checks;
    }
}
echo "Native ICU parity: {$checks} amount/locale cases, preview and Twig helpers match\n";
