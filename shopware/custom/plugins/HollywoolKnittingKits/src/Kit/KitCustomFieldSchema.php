<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * Native Shopware 6.7.12.1 DAL CustomFieldSet payload for knitting kit recipes on `product`.
 *
 * Uses Shopware 6.7 DAL associations (`customFields` and `relations`) and explicitly sets
 * `storeApiAware => false` on every internal recipe, source, provenance, and review field
 * so internal recipe drafts and notes never leak through the Store API.
 */
final class KitCustomFieldSchema
{
    public const SET_NAME = 'hollywool_kit_recipe';

    public const FIELD_ENABLED = 'hollywool_kit_enabled';
    public const FIELD_MANUAL_OVERRIDE = 'hollywool_kit_manual_override';
    public const FIELD_PATTERN_KEY = 'hollywool_kit_pattern_key';
    public const FIELD_SOURCE_DOWNLOAD_ID = 'hollywool_kit_source_download_id';
    public const FIELD_SOURCE_PDF_SHA256 = 'hollywool_kit_source_pdf_sha256';
    public const FIELD_SOURCE_LANGUAGES = 'hollywool_kit_source_languages';
    public const FIELD_MAIN_YARN_PRODUCT_ID = 'hollywool_kit_main_yarn_product_id';
    public const FIELD_CONTRAST_YARN_PRODUCT_ID = 'hollywool_kit_contrast_yarn_product_id';
    public const FIELD_NEEDLE_PRODUCT_IDS = 'hollywool_kit_needle_product_ids';
    public const FIELD_SIZES_JSON = 'hollywool_kit_sizes_json';
    public const FIELD_EXTRACTION_STATUS = 'hollywool_kit_extraction_status';
    public const FIELD_REVIEW_NOTES = 'hollywool_kit_review_notes';

    public const STATUS_DRAFT = 'draft';
    public const STATUS_NEEDS_REVIEW = 'needs_review';
    public const STATUS_VERIFIED = 'verified';

    public const VALID_STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_NEEDS_REVIEW,
        self::STATUS_VERIFIED,
    ];

    /**
     * Shopware 6.7.12.1 DAL CustomFieldSet payload (`customFields` + `relations`).
     *
     * @return array{
     *   name: string,
     *   active: bool,
     *   config: array<string, mixed>,
     *   relations: list<array{entityName: string}>,
     *   customFields: list<array{name: string, type: string, active: bool, storeApiAware: bool, config: array<string, mixed>}>
     * }
     */
    public static function definition(): array
    {
        return [
            'name' => self::SET_NAME,
            'active' => true,
            'config' => [
                'label' => [
                    'en-GB' => 'Knitting kit recipe',
                    'de-DE' => 'Strickset-Rezept',
                    'fr-FR' => 'Recette du kit tricot',
                    'ru-RU' => 'Рецепт набора для вязания',
                ],
            ],
            'relations' => [
                ['entityName' => 'product'],
            ],
            'customFields' => [
                [
                    'name' => self::FIELD_ENABLED,
                    'type' => 'bool',
                    'active' => true,
                    'storeApiAware' => false,
                    'config' => [
                        'label' => ['en-GB' => 'Enable knitting kit', 'ru-RU' => 'Включить набор'],
                        'componentName' => 'sw-field',
                        'customFieldType' => 'checkbox',
                        'type' => 'checkbox',
                        'customFieldPosition' => 1,
                    ],
                ],
                [
                    'name' => self::FIELD_MANUAL_OVERRIDE,
                    'type' => 'bool',
                    'active' => true,
                    'storeApiAware' => false,
                    'config' => [
                        'label' => ['en-GB' => 'Lock manual edits (do not overwrite from PDF)', 'ru-RU' => 'Защитить ручные правки от перезаписи из PDF'],
                        'componentName' => 'sw-field',
                        'customFieldType' => 'checkbox',
                        'type' => 'checkbox',
                        'customFieldPosition' => 2,
                    ],
                ],
                [
                    'name' => self::FIELD_EXTRACTION_STATUS,
                    'type' => 'select',
                    'active' => true,
                    'storeApiAware' => false,
                    'config' => [
                        'label' => ['en-GB' => 'Recipe status', 'ru-RU' => 'Статус рецепта'],
                        'componentName' => 'sw-single-select',
                        'customFieldType' => 'select',
                        'options' => [
                            ['value' => self::STATUS_DRAFT, 'label' => ['en-GB' => 'Draft', 'ru-RU' => 'Черновик']],
                            ['value' => self::STATUS_NEEDS_REVIEW, 'label' => ['en-GB' => 'Needs review', 'ru-RU' => 'Нужна проверка']],
                            ['value' => self::STATUS_VERIFIED, 'label' => ['en-GB' => 'Verified', 'ru-RU' => 'Проверен']],
                        ],
                        'customFieldPosition' => 3,
                    ],
                ],
                [
                    'name' => self::FIELD_PATTERN_KEY,
                    'type' => 'text',
                    'active' => true,
                    'storeApiAware' => false,
                    'config' => [
                        'label' => ['en-GB' => 'Pattern key (URL slug)', 'ru-RU' => 'Ключ схемы (URL slug)'],
                        'componentName' => 'sw-field',
                        'customFieldType' => 'text',
                        'type' => 'text',
                        'customFieldPosition' => 4,
                    ],
                ],
                [
                    'name' => self::FIELD_SOURCE_DOWNLOAD_ID,
                    'type' => 'text',
                    'active' => true,
                    'storeApiAware' => false,
                    'config' => [
                        'label' => ['en-GB' => 'Source PDF download ID', 'ru-RU' => 'ID файла PDF-схемы'],
                        'componentName' => 'sw-field',
                        'customFieldType' => 'text',
                        'type' => 'text',
                        'customFieldPosition' => 5,
                    ],
                ],
                [
                    'name' => self::FIELD_SOURCE_PDF_SHA256,
                    'type' => 'text',
                    'active' => true,
                    'storeApiAware' => false,
                    'config' => [
                        'label' => ['en-GB' => 'Source PDF SHA-256', 'ru-RU' => 'SHA-256 файла PDF'],
                        'componentName' => 'sw-field',
                        'customFieldType' => 'text',
                        'type' => 'text',
                        'customFieldPosition' => 6,
                    ],
                ],
                [
                    'name' => self::FIELD_SOURCE_LANGUAGES,
                    'type' => 'text',
                    'active' => true,
                    'storeApiAware' => false,
                    'config' => [
                        'label' => ['en-GB' => 'Verified PDF languages (comma-separated)', 'ru-RU' => 'Подтверждённые языки PDF (через запятую)'],
                        'componentName' => 'sw-field',
                        'customFieldType' => 'text',
                        'type' => 'text',
                        'customFieldPosition' => 7,
                    ],
                ],
                [
                    'name' => self::FIELD_MAIN_YARN_PRODUCT_ID,
                    'type' => 'select',
                    'active' => true,
                    'storeApiAware' => false,
                    'config' => [
                        'label' => ['en-GB' => 'Main yarn (parent product)', 'ru-RU' => 'Основная пряжа (товар-родитель)'],
                        'componentName' => 'sw-entity-single-select',
                        'customFieldType' => 'entity',
                        'entity' => 'product',
                        'customFieldPosition' => 8,
                    ],
                ],
                [
                    'name' => self::FIELD_CONTRAST_YARN_PRODUCT_ID,
                    'type' => 'select',
                    'active' => true,
                    'storeApiAware' => false,
                    'config' => [
                        'label' => ['en-GB' => 'Contrast yarn (optional parent product)', 'ru-RU' => 'Контрастная пряжа (опционально)'],
                        'componentName' => 'sw-entity-single-select',
                        'customFieldType' => 'entity',
                        'entity' => 'product',
                        'customFieldPosition' => 9,
                    ],
                ],
                [
                    'name' => self::FIELD_NEEDLE_PRODUCT_IDS,
                    'type' => 'select',
                    'active' => true,
                    'storeApiAware' => false,
                    'config' => [
                        'label' => ['en-GB' => 'Recommended needles (optional products)', 'ru-RU' => 'Рекомендуемые спицы (опционально)'],
                        'componentName' => 'sw-entity-multi-id-select',
                        'customFieldType' => 'entity',
                        'entity' => 'product',
                        'customFieldPosition' => 10,
                    ],
                ],
                [
                    'name' => self::FIELD_SIZES_JSON,
                    'type' => 'text',
                    'active' => true,
                    'storeApiAware' => false,
                    'config' => [
                        'label' => ['en-GB' => 'Sizes & quantities JSON', 'ru-RU' => 'Размеры и расход (JSON)'],
                        'componentName' => 'sw-textarea-field',
                        'customFieldType' => 'text',
                        'type' => 'textarea',
                        'customFieldPosition' => 11,
                    ],
                ],
                [
                    'name' => self::FIELD_REVIEW_NOTES,
                    'type' => 'text',
                    'active' => true,
                    'storeApiAware' => false,
                    'config' => [
                        'label' => ['en-GB' => 'Review notes / missing facts', 'ru-RU' => 'Заметки проверки / чего не хватает'],
                        'componentName' => 'sw-textarea-field',
                        'customFieldType' => 'text',
                        'type' => 'textarea',
                        'customFieldPosition' => 12,
                    ],
                ],
            ],
        ];
    }

    /** @return list<string> */
    public static function fieldNames(): array
    {
        return array_values(array_map(
            static fn (array $field): string => $field['name'],
            self::definition()['customFields'],
        ));
    }
}
