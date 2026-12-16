<?php declare(strict_types=1);

function check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "ПРОВАЛ: $message\n");
        exit(1);
    }
}

$plugin = dirname(__DIR__, 3);
$subscriber = file_get_contents($plugin . '/src/Cart/ProductVariantRequiredSubscriber.php');
$error = file_get_contents($plugin . '/src/Cart/ProductVariantRequiredError.php');
$services = file_get_contents($plugin . '/src/Resources/config/services.xml');

check($subscriber !== false, 'subscriber file readable');
check($error !== false, 'error file readable');
check($services !== false, 'services.xml readable');

$childPasses = strpos($subscriber, '$product->getChildCount() <= 0');
$parentErrors = strpos($subscriber, 'addErrors(new ProductVariantRequiredError');
$parentRemoved = strpos($subscriber, 'remove($lineItem->getId())');

check($childPasses !== false, 'childPasses !== false');
check($parentErrors !== false, 'parentErrors !== false');
check($parentRemoved !== false, 'parentRemoved !== false');
check($childPasses < $parentErrors && $parentErrors < $parentRemoved, 'childPasses < parentErrors < parentRemoved');
check(str_contains($error, "ERROR_CODE = 'PRODUCT_VARIANT_REQUIRED'"), "ERROR_CODE = 'PRODUCT_VARIANT_REQUIRED'");
check(str_contains($error, "return 'product-variant-required'"), "return 'product-variant-required'");
check(str_contains($services, 'Hollywool\\Perf\\Cart\\ProductVariantRequiredSubscriber'), 'services.xml references the subscriber');
check(str_contains($services, 'sales_channel.product.repository'), 'services.xml references sales_channel.product.repository');

$messages = [];
foreach (['de-DE', 'en-GB', 'fr-FR', 'ru-RU'] as $locale) {
    $snippet = json_decode(
        (string) file_get_contents($plugin . "/src/Resources/snippet/checkout-errors.$locale.json"),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
    $messages[$locale] = $snippet['checkout']['product-variant-required'] ?? null;
    check(is_string($messages[$locale]) && $messages[$locale] !== '', "$locale checkout-errors snippet is a non-empty string");
}
check(count(array_unique($messages)) === 4, 'all 4 locale messages are distinct');

fwrite(STDOUT, "product variant required contract self-test: ok\n");
