<?php declare(strict_types=1);

/**
 * Locks the restock selection: a subscription taken on a listing card is stored against the family
 * container, so the mail has to fire when a variant of that family comes back, and it has to name
 * the variant. A subscription taken on a product page keeps answering for that product only.
 *
 * The selection is SQL, so it is proved by running it. Needs a throwaway MariaDB:
 *   docker run -d --name hw-notify-test-db -e MARIADB_ROOT_PASSWORD=test -p 13606:3306 mariadb:11
 * Override with HW_TEST_DB_DSN / HW_TEST_DB_USER / HW_TEST_DB_PASSWORD.
 */

use Hollywool\Perf\Service\ProductSubscriptionService;

require_once dirname(__DIR__, 3) . '/src/Service/ProductSubscriptionService.php';

/**
 * Проверка, которую нельзя выключить настройкой.
 *
 * Ревью PR #232: на боевом PHP стоит `zend.assertions=-1`, и там КАЖДЫЙ `assert()`
 * вырезается при компиляции — тест печатал «ок», не проверив ничего. Именно его
 * прогоняли после выкатки 18.08, и он честно молчал.
 */
/**
 * То же для проверок, переписанных из `assert()` пакетно: сообщение необязательно,
 * но выключить их настройкой уже нельзя.
 */
function check_legacy(bool $condition, string $what = 'проверка отбора'): void
{
    check($condition, $what);
}

function check(bool $condition, string $what): void
{
    if (!$condition) {
        fwrite(STDERR, "ПРОВАЛ: {$what}\n");
        exit(1);
    }
}

// --- mail wording: one colour out of twenty must not read as "the yarn is in stock" -------------

check(ProductSubscriptionService::restockScopeLine(false, 0, 0, 'en-GB') === '', 'подписка не на семью — строки нет');
check(ProductSubscriptionService::restockScopeLine(false, 1, 20, 'en-GB') === '', 'подписка на цвет никогда не говорит про семью');
check(str_contains(ProductSubscriptionService::restockScopeLine(true, 1, 20, 'en-GB'), '1 of 20'), 'английская: счёт 1 из 20');
check(str_contains(ProductSubscriptionService::restockScopeLine(true, 1, 20, 'en-GB'), 'still sold out'), 'английская: остальное распродано');
check(str_contains(ProductSubscriptionService::restockScopeLine(true, 1, 20, 'ru-RU'), '1 из 20'), 'русская: счёт 1 из 20');
check(str_contains(ProductSubscriptionService::restockScopeLine(true, 1, 20, 'ru-RU'), 'остальные пока распроданы'), 'русская: остальное распродано');
check(str_contains(ProductSubscriptionService::restockScopeLine(true, 20, 20, 'en-GB'), 'All 20'), 'английская: вернулось всё');
check(!str_contains(ProductSubscriptionService::restockScopeLine(true, 20, 20, 'en-GB'), 'sold out'), 'вернулось всё — про распродано ни слова');
check(str_contains(ProductSubscriptionService::restockScopeLine(true, 20, 20, 'ru-RU'), 'все 20'), 'русская: вернулось всё');

// Немец и француз получают СВОЙ язык, а не английский «для всех остальных» (ревью PR #232).
check(str_contains(ProductSubscriptionService::restockScopeLine(true, 1, 20, 'de-DE'), 'Varianten'), 'немецкая строка по-немецки');
check(!str_contains(ProductSubscriptionService::restockScopeLine(true, 1, 20, 'de-DE'), 'options'), 'в немецкой нет английского');
check(str_contains(ProductSubscriptionService::restockScopeLine(true, 1, 20, 'fr-FR'), 'coloris'), 'французская строка по-французски');
check(!str_contains(ProductSubscriptionService::restockScopeLine(true, 1, 20, 'fr-FR'), 'options are'), 'во французской нет английского');
// Незнакомый язык отвечает английским — это ответ на неизвестное, а не «язык по умолчанию».
check(str_contains(ProductSubscriptionService::restockScopeLine(true, 1, 20, 'it-IT'), '1 of 20'), 'незнакомый язык — английский запасной');

// --- selection ---------------------------------------------------------------------------------

$dsn = getenv('HW_TEST_DB_DSN') ?: 'mysql:host=127.0.0.1;port=13606';
$user = getenv('HW_TEST_DB_USER') ?: 'root';
$password = getenv('HW_TEST_DB_PASSWORD') ?: 'test';

try {
    $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    fwrite(STDOUT, "product subscription restock selection: SKIPPED, no database (" . $e->getMessage() . ")\n");
    fwrite(STDOUT, "mail wording assertions: ok\n");
    exit(3);
}

$schema = 'hw_notify_selftest';
$pdo->exec('DROP DATABASE IF EXISTS `' . $schema . '`');
$pdo->exec('CREATE DATABASE `' . $schema . '`');
$pdo->exec('USE `' . $schema . '`');

$pdo->exec(<<<'SQL'
CREATE TABLE `product` (
    `id` BINARY(16) NOT NULL,
    `version_id` BINARY(16) NOT NULL,
    `parent_id` BINARY(16) NULL,
    `product_number` VARCHAR(64) NOT NULL,
    `active` TINYINT(1) NULL,
    `available` TINYINT(1) NULL,
    `available_stock` INT NULL,
    `min_purchase` INT NULL,
    `option_ids` JSON NULL,
    `product_media_id` BINARY(16) NULL,
    `product_media_version_id` BINARY(16) NULL,
    PRIMARY KEY (`id`, `version_id`)
)
SQL);
$pdo->exec('CREATE TABLE `product_translation` (`product_id` BINARY(16), `product_version_id` BINARY(16), `language_id` BINARY(16), `name` VARCHAR(255))');
$pdo->exec('CREATE TABLE `language` (`id` BINARY(16), `locale_id` BINARY(16))');
$pdo->exec('CREATE TABLE `locale` (`id` BINARY(16), `code` VARCHAR(16))');
$pdo->exec('CREATE TABLE `sales_channel` (`id` BINARY(16), `active` TINYINT(1))');
$pdo->exec('CREATE TABLE `sales_channel_domain` (`sales_channel_id` BINARY(16), `language_id` BINARY(16), `url` VARCHAR(255), `created_at` DATETIME(3))');
$pdo->exec('CREATE TABLE `seo_url` (`foreign_key` BINARY(16), `route_name` VARCHAR(64), `sales_channel_id` BINARY(16), `language_id` BINARY(16), `is_canonical` TINYINT(1), `is_deleted` TINYINT(1), `seo_path_info` VARCHAR(255), `updated_at` DATETIME(3))');
$pdo->exec('CREATE TABLE `product_media` (`id` BINARY(16), `version_id` BINARY(16), `media_id` BINARY(16))');
$pdo->exec('CREATE TABLE `media` (`id` BINARY(16), `path` VARCHAR(255))');
$pdo->exec('CREATE TABLE `property_group_option` (`id` BINARY(16), `property_group_id` BINARY(16))');
$pdo->exec('CREATE TABLE `property_group_option_translation` (`property_group_option_id` BINARY(16), `language_id` BINARY(16), `name` VARCHAR(255))');
$pdo->exec('CREATE TABLE `property_group_translation` (`property_group_id` BINARY(16), `language_id` BINARY(16), `name` VARCHAR(255))');
$pdo->exec('CREATE TABLE `product_visibility` (`product_id` BINARY(16), `product_version_id` BINARY(16), `sales_channel_id` BINARY(16), `visibility` INT)');
$pdo->exec(<<<'SQL'
CREATE TABLE `hollywool_product_subscription` (
    `id` BINARY(16) NOT NULL PRIMARY KEY,
    `product_id` BINARY(16) NOT NULL,
    `product_number` VARCHAR(64) NULL,
    `product_name` VARCHAR(255) NULL,
    `product_url` VARCHAR(512) NULL,
    `email` VARCHAR(255) NOT NULL,
    `sales_channel_id` BINARY(16) NOT NULL,
    `language_id` BINARY(16) NOT NULL,
    `notification_consent_version` VARCHAR(32) NULL,
    `notification_consented_at` DATETIME(3) NULL,
    `status` VARCHAR(32) NOT NULL
)
SQL);

$live = '0fa91ce3e96a4bc2be4bd9ce752c3425';
$id = static fn (string $seed): string => str_pad(bin2hex($seed), 32, '0');

$family = $id('family');
$colourA = $id('colourA');
$colourB = $id('colourB');
$standalone = $id('single');
$channel = $id('channel');
$language = $id('lang');
$localeId = $id('locale');

$exec = static function (string $sql, array $params = []) use ($pdo): void {
    $pdo->prepare($sql)->execute($params);
};

$exec('INSERT INTO `language` VALUES (UNHEX(?), UNHEX(?))', [$language, $localeId]);
$exec('INSERT INTO `locale` VALUES (UNHEX(?), ?)', [$localeId, 'en-GB']);
$exec('INSERT INTO `sales_channel` VALUES (UNHEX(?), 1)', [$channel]);
$exec('INSERT INTO `sales_channel_domain` VALUES (UNHEX(?), UNHEX(?), ?, NOW(3))', [$channel, $language, 'https://shop.test']);

$product = static function (string $productId, ?string $parentId, string $number, int $stock) use ($exec, $live): void {
    $exec(
        'INSERT INTO `product` (`id`, `version_id`, `parent_id`, `product_number`, `active`, `available`, `available_stock`, `min_purchase`) '
        . 'VALUES (UNHEX(?), UNHEX(?), ' . ($parentId === null ? 'NULL' : 'UNHEX(?)') . ', ?, 1, ?, ?, 1)',
        $parentId === null
            ? [$productId, $live, $number, $stock > 0 ? 1 : 0, $stock]
            : [$productId, $live, $parentId, $number, $stock > 0 ? 1 : 0, $stock]
    );
};

// A sold-out family of two colours, plus an unrelated sold-out standalone product.
$product($family, null, 'FAMILY', 0);
$product($colourA, $family, 'FAMILY-A', 0);
$product($colourB, $family, 'FAMILY-B', 0);
$product($standalone, null, 'SINGLE', 0);

foreach ([$family, $colourA, $colourB, $standalone] as $visible) {
    $exec('INSERT INTO `product_visibility` VALUES (UNHEX(?), UNHEX(?), UNHEX(?), 30)', [$visible, $live, $channel]);
}
foreach ([[$family, 'Test Yarn'], [$colourA, 'Test Yarn - Ecru'], [$colourB, 'Test Yarn - Indigo'], [$standalone, 'Single Item']] as [$translated, $name]) {
    $exec('INSERT INTO `product_translation` VALUES (UNHEX(?), UNHEX(?), UNHEX(?), ?)', [$translated, $live, $language, $name]);
}
foreach ([[$family, 'test-yarn'], [$colourA, 'test-yarn-ecru'], [$colourB, 'test-yarn-indigo'], [$standalone, 'single-item']] as [$routed, $path]) {
    $exec(
        'INSERT INTO `seo_url` VALUES (UNHEX(?), ?, UNHEX(?), UNHEX(?), 1, 0, ?, NOW(3))',
        [$routed, 'frontend.detail.page', $channel, $language, $path]
    );
}

$subscribe = static function (string $subscriptionId, string $productId, string $email) use ($exec, $channel, $language): void {
    $exec(
        'INSERT INTO `hollywool_product_subscription` '
        . '(`id`, `product_id`, `product_number`, `product_name`, `product_url`, `email`, `sales_channel_id`, `language_id`, `notification_consent_version`, `notification_consented_at`, `status`) '
        . "VALUES (UNHEX(?), UNHEX(?), 'X', 'Stored name', 'https://shop.test/x', ?, UNHEX(?), UNHEX(?), '2026-05-03', NOW(3), 'active')",
        [$subscriptionId, $productId, $email, $channel, $language]
    );
};

$subscribe($id('subFam'), $family, 'family@test');
$subscribe($id('subCol'), $colourA, 'colour@test');
$subscribe($id('subOne'), $standalone, 'single@test');

$select = static function () use ($pdo, $live): array {
    $statement = $pdo->prepare(ProductSubscriptionService::restockSelectionSql());
    $statement->execute(['liveVersionId' => hex2bin($live)]);

    return $statement->fetchAll(PDO::FETCH_ASSOC);
};

// A targeted run (review PR #232): same selection plus the importer's filter.
// PDO не раскрывает массивы в IN() как DBAL — подставляем именные плейсхолдеры
// и вяжем HEX-строки: UNHEX() делает сервер, и NUL-байты не идут через
// эмулированный prepare.
$targeted = static function (array $hexIds) use ($pdo, $live): array {
    $bind = ['liveVersionId' => hex2bin($live)];
    $marks = [];
    foreach (array_values($hexIds) as $i => $hex) {
        $marks[] = "UNHEX(:pid{$i})";
        $bind["pid{$i}"] = $hex;
    }
    $marks = implode(', ', $marks);
    $statement = $pdo->prepare(
        ProductSubscriptionService::restockSelectionSql()
        . "\n" . str_replace(':productIds', $marks, ProductSubscriptionService::restockTargetedFilterSql())
    );
    $statement->execute($bind);

    return $statement->fetchAll(PDO::FETCH_ASSOC);
};

// The rule the selection used to follow: gate on the subscribed row's own stock.
$oldRuleHits = static function () use ($pdo, $live): int {
    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM `hollywool_product_subscription` s '
        . 'INNER JOIN `product` p ON p.`id` = s.`product_id` AND p.`version_id` = :liveVersionId '
        . "WHERE s.`status` = 'active' AND p.`active` = 1 AND p.`available` = 1 AND p.`available_stock` >= p.`min_purchase`"
    );
    $statement->execute(['liveVersionId' => hex2bin($live)]);

    return (int) $statement->fetchColumn();
};

$byEmail = static function (array $rows): array {
    $indexed = [];
    foreach ($rows as $row) {
        $indexed[$row['email']] = $row;
    }

    return $indexed;
};

// Nothing is back yet: an empty result here means "nothing to send", and it must stay empty.
check_legacy($select() === [], 'everything is sold out, so nothing may be selected');
check_legacy($oldRuleHits() === 0);

// One colour of the family comes back.
$exec('UPDATE `product` SET `available_stock` = 7, `available` = 1 WHERE `id` = UNHEX(?)', [$colourB]);

check_legacy($oldRuleHits() === 0, 'the old rule stays blind when a variant restocks - this is the bug');

$rows = $byEmail($select());
check_legacy(count($rows) === 1, 'exactly the family subscriber is due a mail, got ' . count($rows));
check_legacy(isset($rows['family@test']));
check_legacy($rows['family@test']['productId'] === $colourB, 'the mail must be addressed to the colour that came back');
check_legacy($rows['family@test']['productNumber'] === 'FAMILY-B');
check_legacy($rows['family@test']['productName'] === 'Test Yarn - Indigo', 'the name has to be the colour, not the family');
check_legacy((int) $rows['family@test']['isFamilySubscription'] === 1);
// Знаменатель «X из Y» держит и распроданные цвета: конфигуратор витрины их не
// прячет, а переносит в видимую notify-секцию (main.js, large colour
// configurator). Знаменатель из одних доступных сказал бы «All 1 options are
// back in stock» про семью, где покупатель всё ещё видит распроданные цвета.
check_legacy((int) $rows['family@test']['variantCount'] === 2, 'a sold-out but displayed colour stays in the family denominator');
check_legacy((int) $rows['family@test']['restockedVariantCount'] === 1);
check_legacy($rows['family@test']['seoPath'] === 'test-yarn-indigo', 'links point at the restocked colour');
check_legacy(!isset($rows['colour@test']), 'a colour subscriber is not notified when a different colour returns');
check_legacy(!isset($rows['single@test']));

// Targeted run with the restocked CHILD's id: the family subscription must be
// selected immediately, not wait for the scheduled scan (this is the review bug —
// the old `s.product_id IN` filter returned zero rows here).
$targetedRows = $byEmail($targeted([$colourB]));
check_legacy(isset($targetedRows['family@test']), 'a targeted run by child id still reaches the family subscriber');
check_legacy($targetedRows['family@test']['productId'] === $colourB);
check_legacy(!isset($targetedRows['colour@test']), 'a colour subscriber is not pulled in by another colour\'s targeted run');
check_legacy(!isset($targetedRows['single@test']), 'an unrelated product id selects nothing');
check_legacy($targeted([$standalone]) === [], 'a sold-out product id selects nothing');

// The subscribed colour itself comes back.
$exec('UPDATE `product` SET `available_stock` = 3, `available` = 1 WHERE `id` = UNHEX(?)', [$colourA]);

$rows = $byEmail($select());
check_legacy(count($rows) === 2);
check_legacy(isset($rows['colour@test']), 'the product-page path still fires for its own colour');
check_legacy($rows['colour@test']['productId'] === $colourA, 'a colour subscription is answered by that colour, unchanged');
check_legacy((int) $rows['colour@test']['isFamilySubscription'] === 0);
check_legacy($rows['colour@test']['productName'] === 'Test Yarn - Ecru');
check_legacy((int) $rows['family@test']['restockedVariantCount'] === 2);
check_legacy((int) $rows['family@test']['variantCount'] === 2, 'both colours back on the shelf, the denominator counts them both');
// A targeted run by the other child's id reaches the family subscription too
// (the family has restocked variants either way).
$targetedRows = $byEmail($targeted([$colourA]));
check_legacy(isset($targetedRows['family@test']) && isset($targetedRows['colour@test']), 'a targeted run matches child and family subscriptions');

// An inactive child leaves the denominator: it is not a storefront option that
// could come back, so «1 of 1» must not count it as sold-out (review PR #232).
$exec('UPDATE `product` SET `active` = 0 WHERE `id` = UNHEX(?)', [$colourA]);
$rows = $byEmail($select());
check_legacy((int) $rows['family@test']['variantCount'] === 1, 'a deactivated colour leaves the family size');
check_legacy((int) $rows['family@test']['restockedVariantCount'] === 1, 'restocked count stays over the same active set');
$exec('UPDATE `product` SET `active` = 1 WHERE `id` = UNHEX(?)', [$colourA]);

// A standalone product with no variants behaves exactly as before.
$exec('UPDATE `product` SET `available_stock` = 4, `available` = 1 WHERE `id` = UNHEX(?)', [$standalone]);

$rows = $byEmail($select());
check_legacy(isset($rows['single@test']));
check_legacy($rows['single@test']['productId'] === $standalone);
check_legacy((int) $rows['single@test']['isFamilySubscription'] === 0);
check_legacy((int) $rows['single@test']['variantCount'] === 0);
check_legacy(ProductSubscriptionService::restockScopeLine(false, 0, 0, false) === '');

// A container that carries stock of its own is still answered by the variant: the variant is what
// a buyer can actually put in the basket.
$exec('UPDATE `product` SET `available_stock` = 99, `available` = 1 WHERE `id` = UNHEX(?)', [$family]);
$rows = $byEmail($select());
check_legacy($rows['family@test']['productId'] !== $family, 'the family container is never the mail target while a variant is available');
check_legacy(in_array($rows['family@test']['productId'], [$colourA, $colourB], true));
$exec('UPDATE `product` SET `available_stock` = 0, `available` = 0 WHERE `id` = UNHEX(?)', [$family]);

// A deactivated family stops answering even though a variant has stock.
$exec('UPDATE `product` SET `active` = 0 WHERE `id` = UNHEX(?)', [$family]);
$rows = $byEmail($select());
check_legacy(!isset($rows['family@test']), 'a deactivated family sends nothing');
check_legacy(isset($rows['colour@test']) && isset($rows['single@test']), 'the other paths are untouched');

$pdo->exec('DROP DATABASE `' . $schema . '`');

fwrite(STDOUT, "product subscription restock selection self-test: ok\n");
