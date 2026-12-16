<?php declare(strict_types=1);

/**
 * Pure self-test for the EU-UI-05 fix (leaf: filtered listing leads to the
 * matching variant). A listing filtered by a property (e.g. «4.5 mm») used to
 * send a variant parent's card CTA to whatever child had the most stock — a
 * different size. The card must instead pick the child carrying the filtered
 * property option, and must never invent a fallback child when nothing matches
 * (the caller then links to the parent).
 *
 * The decision is pure (no Symfony services, no DB) so it runs here and its
 * negative mutation is a real red: dropping the property check below makes the
 * "wrong size" cases fail.
 *
 * Run: php tests/Unit/Storefront/ProductCardFilterVariantPureSelfTest.php
 *      php tests/Unit/Storefront/ProductCardFilterVariantPureSelfTest.php --all
 */

function check(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    if (!in_array('--all', $_SERVER['argv'] ?? [], true)) {
        fwrite(STDERR, "ПРОВАЛ: $message\n");
        exit(1);
    }
    $GLOBALS['failures'][] = $message;
}

function report(): void
{
    if (empty($GLOBALS['failures'])) {
        return;
    }
    foreach ($GLOBALS['failures'] as $message) {
        fwrite(STDERR, "ПРОВАЛ: $message\n");
    }
    exit(1);
}

require dirname(__DIR__, 3) . '/src/Storefront/ProductCard/ProductCardVariantPresenter.php';

use Hollywool\Perf\Storefront\ProductCard\ProductCardVariantPresenter;

$presenter = new ProductCardVariantPresenter();

// --- filterPropertyIds: string / list / junk / empty ---
check($presenter->filterPropertyIds('0901834f, 1111') === ['0901834f', '1111'], 'comma string parses to ids');
check($presenter->filterPropertyIds('0901834f|1111') === ['0901834f', '1111'], 'pipe string parses to ids');
check($presenter->filterPropertyIds('a|b,c') === ['a', 'b', 'c'], 'pipe and comma both split');
check($presenter->filterPropertyIds(['0901834f', '0901834f']) === ['0901834f'], 'list is de-duplicated');
check($presenter->filterPropertyIds('  ') === [], 'blank string is no filter');
check($presenter->filterPropertyIds(null) === [], 'null is no filter');
check($presenter->filterPropertyIds(42) === [], 'scalar is no filter');
check($presenter->filterPropertyIds(['a', null, ' ']) === ['a'], 'non-scalar/blank entries are dropped');
check($presenter->filterPropertyIds(['0901834F']) === ['0901834f'], 'ids are lowercased');

$filter = ['0901834f']; // «4.5 mm»
$sizeOnly = [
    ['productId' => 'child-325', 'productNumber' => 'SKU-325', 'orderable' => true, 'propertyIds' => ['round-325']],
];
$matches45 = [
    ['productId' => 'child-45-13', 'productNumber' => 'SKU-4513', 'orderable' => true, 'propertyIds' => ['0901834f', 'len-13']],
    ['productId' => 'child-45-09', 'productNumber' => 'SKU-4509', 'orderable' => true, 'propertyIds' => ['0901834f', 'len-09']],
];

// --- active filter: the matching child wins, not the top-stock one ---
check(
    ($presenter->selectFilterMatchingVariant($sizeOnly, $filter)['productId'] ?? '') === '',
    'no matching child -> empty (caller falls back to parent, never a wrong size)'
);
check(
    ($presenter->selectFilterMatchingVariant($matches45, $filter)['productId'] ?? '') === 'child-45-13',
    'matching child wins'
);
check(
    ($presenter->selectFilterMatchingVariant($matches45, $filter)['productNumber'] ?? '') === 'SKU-4513',
    'matching child carries its product number'
);
check(
    ($presenter->selectFilterMatchingVariant([
        ['productId' => 'child-45-13', 'orderable' => false, 'propertyIds' => ['0901834f']],
        ['productId' => 'child-45-09', 'orderable' => true, 'propertyIds' => ['0901834f']],
    ], $filter)['productId'] ?? '') === 'child-45-09',
    'a non-orderable match is skipped for an orderable one'
);
check(
    ($presenter->selectFilterMatchingVariant([
        ['productId' => 'child-45-13', 'orderable' => false, 'propertyIds' => ['0901834f']],
    ], $filter)['productId'] ?? '') === 'child-45-13',
    'an unavailable matching child keeps its navigation identity'
);
check(
    ($presenter->selectFilterMatchingVariant($matches45, ['0901834F'])['productId'] ?? '') === 'child-45-13',
    'match is case-insensitive'
);
check(
    $presenter->selectFilterMatchingVariant($matches45, ['other-id']) === [],
    'unrelated filter -> empty'
);
check(
    ($presenter->selectFilterMatchingVariant([
        ['productId' => 'child-partial', 'productNumber' => 'SKU-partial', 'orderable' => true, 'propertyIds' => ['0901834f']],
    ], ['0901834f', 'len-09'])['productId'] ?? '') === '',
    'a child matching only part of the filter never wins'
);
check(
    ($presenter->selectFilterMatchingVariant([
        ['productId' => 'child-partial', 'orderable' => true, 'propertyIds' => ['0901834f']],
        ['productId' => 'child-full', 'productNumber' => 'SKU-full', 'orderable' => true, 'propertyIds' => ['0901834f', 'len-09']],
    ], ['0901834f', 'len-09'])['productId'] ?? '') === 'child-full',
    'a child carrying every active selection wins over a partial match'
);
check(
    ($presenter->selectFilterMatchingVariant([
        ['productId' => 'child-full', 'orderable' => false, 'propertyIds' => ['0901834f', 'len-09']],
    ], ['0901834f', 'len-09'])['productId'] ?? '') === 'child-full',
    'an unavailable complete match keeps its navigation identity'
);
check(
    $presenter->selectFilterMatchingVariant([
        ['productId' => 'child-45-13', 'orderable' => true],
    ], $filter) === [],
    'candidate without properties never matches'
);

// --- no filter: the old path is untouched (this method stays out of it) ---
check(
    $presenter->selectFilterMatchingVariant($matches45, []) === [],
    'no filter -> empty (existing preferred-child path keeps working)'
);

report();
fwrite(STDOUT, "OK: filter-variant selection\n");
