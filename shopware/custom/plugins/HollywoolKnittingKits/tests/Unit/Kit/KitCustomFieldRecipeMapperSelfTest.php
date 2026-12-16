<?php declare(strict_types=1);

require_once __DIR__ . '/../../../src/Kit/DraftReadiness.php';
require_once __DIR__ . '/../../../src/Kit/DraftRecipeKey.php';
require_once __DIR__ . '/../../../src/Kit/KitCustomFieldSchema.php';
require_once __DIR__ . '/../../../src/Kit/KitCustomFieldRecipeMapper.php';

use Hollywool\KnittingKits\Kit\KitCustomFieldRecipeMapper;
use Hollywool\KnittingKits\Kit\KitCustomFieldSchema;

function assertSameValue(mixed $expected, mixed $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL [{$label}]: expected " . json_encode($expected) . ', got ' . json_encode($actual) . "\n");
        exit(1);
    }
}

$mapper = new KitCustomFieldRecipeMapper();
$patternId = str_repeat('a', 32);
$downloadId = str_repeat('b', 32);
$mainYarnId = str_repeat('1', 32);
$contrastYarnId = str_repeat('2', 32);
$needleId = str_repeat('3', 32);
$sha256 = str_repeat('f', 64);

$verifiedSource = [
    'pattern_product_id' => $patternId,
    'product_active' => true,
    'product_version_id' => KitCustomFieldRecipeMapper::LIVE_VERSION_ID,
    'attached_download_ids' => [$downloadId],
    'actual_download_sha256_by_id' => [$downloadId => $sha256],
    'verified_pdf_languages' => ['en', 'ru'],
];

// 1. Shopware 6.7.12.1 DAL schema shape: customFields + relations + storeApiAware=false
$schema = KitCustomFieldSchema::definition();
assertSameValue('hollywool_kit_recipe', $schema['name'], 'schema set name');
assertSameValue([['entityName' => 'product']], $schema['relations'], 'DAL relations');
assertSameValue(false, \array_key_exists('fields', $schema), 'no non-DAL top-level fields');
assertSameValue(false, \array_key_exists('entityName', $schema), 'no non-DAL top-level entityName');
$byName = [];
foreach ($schema['customFields'] as $field) {
    assertSameValue(false, $field['storeApiAware'], 'storeApiAware false for ' . $field['name']);
    $byName[$field['name']] = $field;
}
assertSameValue('sw-entity-single-select', $byName[KitCustomFieldSchema::FIELD_MAIN_YARN_PRODUCT_ID]['config']['componentName'], 'main yarn picker');
assertSameValue('sw-entity-multi-id-select', $byName[KitCustomFieldSchema::FIELD_NEEDLE_PRODUCT_IDS]['config']['componentName'], 'needle multi picker');
assertSameValue('checkbox', $byName[KitCustomFieldSchema::FIELD_MANUAL_OVERRIDE]['config']['customFieldType'], 'manual override checkbox');

// 2. Valid verified custom fields compile when bound to active live product + attached download + actual SHA
$validCustomFields = [
    KitCustomFieldSchema::FIELD_ENABLED => true,
    KitCustomFieldSchema::FIELD_MANUAL_OVERRIDE => false,
    KitCustomFieldSchema::FIELD_EXTRACTION_STATUS => KitCustomFieldSchema::STATUS_VERIFIED,
    KitCustomFieldSchema::FIELD_PATTERN_KEY => 'semiprecious',
    KitCustomFieldSchema::FIELD_SOURCE_DOWNLOAD_ID => $downloadId,
    KitCustomFieldSchema::FIELD_SOURCE_PDF_SHA256 => $sha256,
    KitCustomFieldSchema::FIELD_SOURCE_LANGUAGES => 'en, ru',
    KitCustomFieldSchema::FIELD_MAIN_YARN_PRODUCT_ID => $mainYarnId,
    KitCustomFieldSchema::FIELD_CONTRAST_YARN_PRODUCT_ID => $contrastYarnId,
    KitCustomFieldSchema::FIELD_NEEDLE_PRODUCT_IDS => [$needleId],
    KitCustomFieldSchema::FIELD_SIZES_JSON => json_encode([
        [
            'size_key' => 'i',
            'size_label' => 'I',
            'roles' => [
                ['role_key' => 'main', 'kind' => 'yarn', 'quantity' => 6, 'optional' => false, 'source_page' => 2],
                ['role_key' => 'contrast', 'kind' => 'yarn', 'quantity' => 2, 'optional' => false, 'source_page' => 2],
                ['role_key' => 'needle_main', 'kind' => 'needle', 'quantity' => 1, 'optional' => true, 'needle_mm' => 4.0, 'needle_length_cm' => 80, 'source_page' => 2],
            ],
        ],
        [
            'size_key' => 'ii',
            'size_label' => 'II',
            'roles' => [
                ['role_key' => 'main', 'kind' => 'yarn', 'quantity' => 7, 'optional' => false, 'source_page' => 2],
                ['role_key' => 'contrast', 'kind' => 'yarn', 'quantity' => 2, 'optional' => false, 'source_page' => 2],
            ],
        ],
    ], JSON_THROW_ON_ERROR),
];

$compiled = $mapper->compile($validCustomFields, $verifiedSource);
assertSameValue('ready', $compiled['status'], 'valid compiles ready');
assertSameValue([], $compiled['problems'], 'valid has zero problems');
assertSameValue(['en', 'ru'], $compiled['languages'], 'verified languages parsed');
// Admin API stores a registered bool custom field as 1: it must count as enabled; 0 must not.
assertSameValue('ready', $mapper->compile([KitCustomFieldSchema::FIELD_ENABLED => 1] + $validCustomFields, $verifiedSource)['status'], 'enabled stored as 1 compiles');
assertSameValue(true, \in_array('kit_not_enabled', $mapper->compile([KitCustomFieldSchema::FIELD_ENABLED => 0] + $validCustomFields, $verifiedSource)['problems'], true), 'enabled stored as 0 blocked');
assertSameValue(2, \count($compiled['recipes']), 'two sizes compiled');
assertSameValue('draft-semiprecious-ffffffff-i', $compiled['recipes'][0]['recipe_key'], 'recipe key format');

// 3. Inactive product, non-live version, detached download, and missing/mismatched SHA ALL block
$badBinding = [
    'pattern_product_id' => $patternId,
    'product_active' => false,
    'product_version_id' => str_repeat('0', 32),
    'attached_download_ids' => [str_repeat('c', 32)],
    'actual_download_sha256_by_id' => [],
];
$blocked = $mapper->compile($validCustomFields, $badBinding);
assertSameValue('blocked', $blocked['status'], 'unbound source blocked');
assertSameValue(true, \in_array('pattern_product_inactive', $blocked['problems'], true), 'inactive product flagged');
assertSameValue(true, \in_array('invalid_product_version_id', $blocked['problems'], true), 'non-live version flagged');
assertSameValue(true, \in_array('download_not_attached_to_product', $blocked['problems'], true), 'detached download flagged');
assertSameValue(true, \in_array('missing_verified_pdf_sha256', $blocked['problems'], true), 'missing actual sha flagged');
assertSameValue([], $blocked['recipes'], 'blocked emits zero recipes');

// 4. Stale PDF SHA-256 blocks compilation
$staleSource = $verifiedSource;
$staleSource['actual_download_sha256_by_id'] = [$downloadId => str_repeat('e', 64)];
$stale = $mapper->compile($validCustomFields, $staleSource);
assertSameValue('blocked', $stale['status'], 'stale sha blocked');
assertSameValue(['pdf_sha256_mismatch'], $stale['problems'], 'stale sha reason');

// 5. Manual override lock strictly preserves human edits in Admin
$humanEdited = [
    KitCustomFieldSchema::FIELD_ENABLED => true,
    KitCustomFieldSchema::FIELD_MANUAL_OVERRIDE => true,
    KitCustomFieldSchema::FIELD_EXTRACTION_STATUS => KitCustomFieldSchema::STATUS_NEEDS_REVIEW,
    KitCustomFieldSchema::FIELD_PATTERN_KEY => 'custom-slug',
    KitCustomFieldSchema::FIELD_MAIN_YARN_PRODUCT_ID => $mainYarnId,
    KitCustomFieldSchema::FIELD_SIZES_JSON => '[{"size_key":"s","size_label":"S","roles":[]}]',
];
$extracted = [
    KitCustomFieldSchema::FIELD_ENABLED => true,
    KitCustomFieldSchema::FIELD_EXTRACTION_STATUS => KitCustomFieldSchema::STATUS_VERIFIED,
    KitCustomFieldSchema::FIELD_PATTERN_KEY => 'overwritten-slug',
    KitCustomFieldSchema::FIELD_MAIN_YARN_PRODUCT_ID => $contrastYarnId,
    KitCustomFieldSchema::FIELD_SIZES_JSON => '[]',
];
$mergeLocked = $mapper->mergeExtracted($humanEdited, $extracted);
assertSameValue('preserved_manual_override', $mergeLocked['action'], 'manual override preserved');
assertSameValue($humanEdited, $mergeLocked['customFields'], 'manual override untouched');

// 6. Verified recipe is also preserved without overwriting
$mergeVerified = $mapper->mergeExtracted($validCustomFields, $extracted);
assertSameValue('preserved_verified', $mergeVerified['action'], 'verified preserved');
assertSameValue($validCustomFields, $mergeVerified['customFields'], 'verified untouched');

// 7. Draft merge never auto-enables, never auto-verifies, and preserves human-chosen yarn picker
$draftExisting = [
    KitCustomFieldSchema::FIELD_MAIN_YARN_PRODUCT_ID => $mainYarnId,
    KitCustomFieldSchema::FIELD_EXTRACTION_STATUS => KitCustomFieldSchema::STATUS_DRAFT,
];
$mergeDraft = $mapper->mergeExtracted($draftExisting, $extracted);
assertSameValue('merged_draft', $mergeDraft['action'], 'draft merged');
assertSameValue(false, $mergeDraft['customFields'][KitCustomFieldSchema::FIELD_ENABLED], 'never auto-enables');
assertSameValue(KitCustomFieldSchema::STATUS_NEEDS_REVIEW, $mergeDraft['customFields'][KitCustomFieldSchema::FIELD_EXTRACTION_STATUS], 'never auto-verifies');
assertSameValue($mainYarnId, $mergeDraft['customFields'][KitCustomFieldSchema::FIELD_MAIN_YARN_PRODUCT_ID], 'preserves human yarn choice');

// 8. Needle-only kit blocks; sync does NOT require verified_pdf_languages (Wave 1 ships without PDF language label)
$needleOnly = $validCustomFields;
$needleOnly[KitCustomFieldSchema::FIELD_SIZES_JSON] = json_encode([
    [
        'size_key' => 'one',
        'size_label' => 'One size',
        'roles' => [
            ['role_key' => 'needle_main', 'kind' => 'needle', 'quantity' => 1, 'optional' => false, 'needle_mm' => 4.0, 'source_page' => 2],
        ],
    ],
], JSON_THROW_ON_ERROR);
$needleOnlyRes = $mapper->compile($needleOnly, $verifiedSource);
assertSameValue('blocked', $needleOnlyRes['status'], 'needle-only blocked');
assertSameValue(true, \in_array('one:missing_required_yarn_role', $needleOnlyRes['problems'], true), 'missing required yarn role flagged');

$noLangSource = $verifiedSource;
unset($noLangSource['verified_pdf_languages']);
$noLangRes = $mapper->compile($validCustomFields, $noLangSource);
assertSameValue('ready', $noLangRes['status'], 'sync does not require verified_pdf_languages');
assertSameValue(false, \in_array('missing_verified_pdf_languages', $noLangRes['problems'], true), 'missing_verified_pdf_languages dropped');

// 9. Multi-colour yoke roles (contrast_1..contrast_4, e.g. Crystal / Snowberry) bind to contrast or main yarn
$yokeCf = $validCustomFields;
$yokeCf[KitCustomFieldSchema::FIELD_CONTRAST_YARN_PRODUCT_ID] = '';
$yokeCf[KitCustomFieldSchema::FIELD_PATTERN_KEY] = 'crystal';
$yokeCf[KitCustomFieldSchema::FIELD_SIZES_JSON] = json_encode([
    [
        'size_key' => 'i',
        'size_label' => 'I (42–44)',
        'roles' => [
            ['role_key' => 'main', 'kind' => 'yarn', 'quantity' => 5, 'optional' => false, 'source_page' => 2],
            ['role_key' => 'contrast_1', 'kind' => 'yarn', 'quantity' => 1, 'optional' => false, 'source_page' => 2],
            ['role_key' => 'contrast_2', 'kind' => 'yarn', 'quantity' => 1, 'optional' => false, 'source_page' => 2],
            ['role_key' => 'contrast_3', 'kind' => 'yarn', 'quantity' => 1, 'optional' => false, 'source_page' => 2],
            ['role_key' => 'contrast_4', 'kind' => 'yarn', 'quantity' => 1, 'optional' => false, 'source_page' => 2],
        ],
    ],
], JSON_THROW_ON_ERROR);
$yokeRes = $mapper->compile($yokeCf, $verifiedSource);
assertSameValue('ready', $yokeRes['status'], 'multi-colour yoke compiles ready');
assertSameValue(5, \count($yokeRes['recipes'][0]['roles']), '5 yarn roles compiled');
assertSameValue([$mainYarnId], $yokeRes['recipes'][0]['roles'][4]['optionProductIds'], 'contrast_4 bound to main yarn line');

echo "KitCustomFieldRecipeMapperSelfTest: OK (9 assertion groups passed)\n";
