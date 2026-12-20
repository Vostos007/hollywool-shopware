<?php declare(strict_types=1);

require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Service/NotifyMeCartLink.php';
require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Service/ProductSubscriptionService.php';

use Hollywool\Perf\Service\NotifyMeCartLink;
use Hollywool\Perf\Service\ProductSubscriptionService;

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}

$link = new NotifyMeCartLink('test-secret');
$url = $link->build(
    'https://hollywool.eu',
    str_repeat('c', 32),
    str_repeat('a', 32),
    4,
    2_000_000_000
);
parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

expect(
    $link->verify(
        $query,
        1_900_000_000,
        'https://hollywool.eu',
        str_repeat('c', 32)
    ) === [
        'productId' => str_repeat('a', 32),
        'quantity' => 4,
    ],
    'valid signed link must round-trip'
);

$tampered = $query;
$tampered['quantity'] = '9';
try {
    $link->verify($tampered, 1_900_000_000, 'https://hollywool.eu', str_repeat('c', 32));
    expect(false, 'tampered quantity must fail');
} catch (InvalidArgumentException $exception) {
    expect($exception->getMessage() === 'invalid signature', 'tamper failure must be explicit');
}

try {
    $link->verify($query, 2_000_000_001, 'https://hollywool.eu', str_repeat('c', 32));
    expect(false, 'expired link must fail');
} catch (InvalidArgumentException $exception) {
    expect($exception->getMessage() === 'link expired', 'expiry failure must be explicit');
}

try {
    $link->build('https://hollywool.eu', str_repeat('c', 32), str_repeat('b', 32), 101, 2_000_000_000);
    expect(false, 'quantity above the bound must fail');
} catch (InvalidArgumentException $exception) {
    expect($exception->getMessage() === 'invalid quantity', 'quantity failure must be explicit');
}

try {
    $link->verify($query, 1_900_000_000, 'https://hollywool.eu/de', str_repeat('c', 32));
    expect(false, 'another domain must fail');
} catch (InvalidArgumentException $exception) {
    expect($exception->getMessage() === 'invalid signature', 'domain binding must be explicit');
}

try {
    $link->verify($query, 1_900_000_000, 'https://hollywool.eu', str_repeat('d', 32));
    expect(false, 'another sales channel must fail');
} catch (InvalidArgumentException $exception) {
    expect($exception->getMessage() === 'invalid sales channel', 'sales-channel binding must be explicit');
}

// Почта «снова в наличии» ушла из PHP-строителей в нативный mail-шаблон
// (ревью PR #272): Reflection на удалённые buildHtmlMail/buildPlainMail больше не
// существует. Контракт перенесён: тип шаблона назван, отправка идёт через шаблон
// с рабочим reply-адресом, и зачистка строителей не даёт им вернуться тихо.
$subscription = (new ReflectionClass(ProductSubscriptionService::class))->newInstanceWithoutConstructor();
expect(
    defined(ProductSubscriptionService::class . '::RESTOCK_MAIL_TEMPLATE_TYPE'),
    'restock letters must name their native mail template type'
);
expect(
    ProductSubscriptionService::RESTOCK_MAIL_TEMPLATE_TYPE === 'hollywool_product_restocked',
    'template technical name must match the installer contract'
);
expect(
    !method_exists($subscription, 'buildHtmlMail') && !method_exists($subscription, 'buildPlainMail'),
    'the PHP mail builders must stay removed: the letter lives in the mail template'
);

$serviceSource = (string) file_get_contents(
    __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Service/ProductSubscriptionService.php'
);
expect(
    str_contains($serviceSource, "'templateId' => \$template->getId()"),
    'the restock mail must be sent through the native mail template'
);
expect(
    str_contains($serviceSource, "'replyTo' => 'info@hollywool.eu'"),
    'the restock mail must carry a working reply address (the sender has no inbox)'
);
expect(
    str_contains($serviceSource, "`status` = IF(`status` = 'sending', 'sending', 'active')"),
    'a repeated subscription must not requeue an in-flight email'
);
expect(
    str_contains($serviceSource, "AND sc.`active` = 1"),
    'notification eligibility must require an active sales channel'
);
expect(
    str_contains($serviceSource, 'hollywool.product_subscription.restock_mail_template_missing'),
    'a missing template must gate the scan instead of burning subscriptions'
);

fwrite(STDOUT, "notify-me cart link contract: OK\n");
