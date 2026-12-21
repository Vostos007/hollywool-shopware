<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * Pure-PHP compiler & merge policy between native Shopware product Custom Fields
 * (`hollywool_kit_*`) and verified `hollywool_kit_recipe` rows.
 *
 * Invariants:
 *  - Mandatory verified source binding: compile() requires an explicit verified source record
 *    proving the exact active live-version pattern product, its attached download IDs, and the
 *    actual SHA-256 of the attached PDF (never accepts unverified/null SHA or detached download).
 *  - Zero guessing: refuses incomplete quantities, unverified status, stale SHA-256,
 *    unverified language codes, duplicate size keys, or any DraftReadiness problem.
 *  - Preserves staff manual edits: when `hollywool_kit_manual_override` is true (or status is
 *    already `verified`), autonomous PDF extraction never overwrites human-edited fields.
 */
final class KitCustomFieldRecipeMapper
{
    public const LIVE_VERSION_ID = '0fa91ce3e96a4bc2be4bd9ce752c3425';

    private const VALID_LANGUAGES = ['en', 'de', 'fr', 'ru'];
    private const VALID_ROLE_KINDS = ['yarn', 'needle', 'marker', 'other'];

    public function __construct(
        private readonly DraftReadiness $readiness = new DraftReadiness(),
    ) {
    }

    /**
     * Compile native product customFields into validated recipe records against a mandatory
     * verified product/version/download/SHA binding.
     *
     * @param array<string, mixed> $customFields
     * @param array{
     *   pattern_product_id: string,
     *   product_active: bool,
     *   product_version_id: string,
     *   attached_download_ids: list<string>,
     *   actual_download_sha256_by_id: array<string, string>,
     *   verified_pdf_languages: list<string>
     * } $verifiedSource
     *
     * @return array{
     *   status: 'ready'|'blocked',
     *   problems: list<string>,
     *   languages: list<string>,
     *   recipes: list<array{
     *     recipe_key: string,
     *     pattern_key: string,
     *     pattern_product_id: string,
     *     size_key: string,
     *     size_label: string,
     *     sort: int,
     *     source_download_id: string,
     *     source_sha256: string,
     *     source_languages: list<string>,
     *     roles: list<array{
     *       key: string,
     *       kind: string,
     *       quantity: int,
     *       optional: bool,
     *       sort: int,
     *       needleMm: ?float,
     *       needleLengthCm: ?int,
     *       optionProductIds: list<string>,
     *       sourcePage: ?int
     *     }>
     *   }>
     * }
     */
    public function compile(array $customFields, array $verifiedSource): array
    {
        $problems = [];
        $patternProductId = strtolower(self::str($verifiedSource['pattern_product_id'] ?? null));
        if (!self::isHex32($patternProductId)) {
            $problems[] = 'invalid_pattern_product_id';
        }
        if (($verifiedSource['product_active'] ?? false) !== true) {
            $problems[] = 'pattern_product_inactive';
        }
        $productVersionId = strtolower(self::str($verifiedSource['product_version_id'] ?? null));
        if ($productVersionId !== self::LIVE_VERSION_ID) {
            $problems[] = 'invalid_product_version_id';
        }

        if (!self::flag($customFields[KitCustomFieldSchema::FIELD_ENABLED] ?? false)) {
            $problems[] = 'kit_not_enabled';
        }

        $extractionStatus = self::str($customFields[KitCustomFieldSchema::FIELD_EXTRACTION_STATUS] ?? null);
        if ($extractionStatus !== KitCustomFieldSchema::STATUS_VERIFIED) {
            $problems[] = 'status_not_verified:' . ($extractionStatus !== '' ? $extractionStatus : 'missing');
        }

        $patternKey = self::str($customFields[KitCustomFieldSchema::FIELD_PATTERN_KEY] ?? null);
        if (!preg_match('/^[a-z0-9][a-z0-9\-]{0,63}$/', $patternKey)) {
            $problems[] = 'invalid_pattern_key';
        }

        $attachedDownloadIds = array_values(array_filter(
            array_map(
                static fn (mixed $id): string => strtolower(self::str($id)),
                \is_array($verifiedSource['attached_download_ids'] ?? null) ? $verifiedSource['attached_download_ids'] : [],
            ),
            static fn (string $id): bool => self::isHex32($id),
        ));
        $actualShaById = [];
        foreach (\is_array($verifiedSource['actual_download_sha256_by_id'] ?? null) ? $verifiedSource['actual_download_sha256_by_id'] : [] as $k => $v) {
            $kNorm = strtolower(self::str($k));
            $vNorm = strtolower(self::str($v));
            if (self::isHex32($kNorm) && self::isHex64($vNorm)) {
                $actualShaById[$kNorm] = $vNorm;
            }
        }

        $downloadId = strtolower(self::str($customFields[KitCustomFieldSchema::FIELD_SOURCE_DOWNLOAD_ID] ?? null));
        if (!self::isHex32($downloadId)) {
            $problems[] = 'invalid_source_download_id';
        } elseif (!\in_array($downloadId, $attachedDownloadIds, true)) {
            $problems[] = 'download_not_attached_to_product';
        }

        $sha256 = strtolower(self::str($customFields[KitCustomFieldSchema::FIELD_SOURCE_PDF_SHA256] ?? null));
        if (!self::isHex64($sha256)) {
            $problems[] = 'invalid_source_pdf_sha256';
        } elseif (!isset($actualShaById[$downloadId])) {
            $problems[] = 'missing_verified_pdf_sha256';
        } elseif ($actualShaById[$downloadId] !== $sha256) {
            $problems[] = 'pdf_sha256_mismatch';
        }

        [$languages, $langProblems] = self::parseLanguages($customFields[KitCustomFieldSchema::FIELD_SOURCE_LANGUAGES] ?? null);
        $problems = [...$problems, ...$langProblems];

        $mainYarnId = self::nullableHex32($customFields[KitCustomFieldSchema::FIELD_MAIN_YARN_PRODUCT_ID] ?? null, 'invalid_main_yarn_product_id', $problems);
        $contrastYarnId = self::nullableHex32($customFields[KitCustomFieldSchema::FIELD_CONTRAST_YARN_PRODUCT_ID] ?? null, 'invalid_contrast_yarn_product_id', $problems);
        $needleProductIds = self::parseHex32List($customFields[KitCustomFieldSchema::FIELD_NEEDLE_PRODUCT_IDS] ?? null, 'invalid_needle_product_id', $problems);

        $sizesRaw = $customFields[KitCustomFieldSchema::FIELD_SIZES_JSON] ?? null;
        if (\is_string($sizesRaw)) {
            $decoded = json_decode($sizesRaw, true);
            if (json_last_error() !== JSON_ERROR_NONE || !\is_array($decoded)) {
                $problems[] = 'invalid_sizes_json';
                $decoded = [];
            }
        } elseif (\is_array($sizesRaw)) {
            $decoded = $sizesRaw;
        } else {
            $problems[] = 'missing_sizes_json';
            $decoded = [];
        }

        if ($decoded === [] && !\in_array('invalid_sizes_json', $problems, true) && !\in_array('missing_sizes_json', $problems, true)) {
            $problems[] = 'empty_sizes';
        }

        $recipes = [];
        $seenSizeKeys = [];
        $sort = 0;

        foreach ($decoded as $idx => $entry) {
            if (!\is_array($entry)) {
                $problems[] = 'invalid_size_entry:' . $idx;
                continue;
            }
            $sizeKey = strtolower(self::str($entry['size_key'] ?? null));
            $sizeLabel = self::str($entry['size_label'] ?? null);
            if (!preg_match('/^[a-z0-9][a-z0-9_\-]{0,31}$/', $sizeKey)) {
                $problems[] = 'invalid_size_key:' . $idx;
                continue;
            }
            if ($sizeLabel === '' || \strlen($sizeLabel) > 64) {
                $problems[] = 'invalid_size_label:' . $sizeKey;
                continue;
            }
            if (isset($seenSizeKeys[$sizeKey])) {
                $problems[] = 'duplicate_size_key:' . $sizeKey;
                continue;
            }
            $seenSizeKeys[$sizeKey] = true;

            $rawRoles = $entry['roles'] ?? null;
            if (!\is_array($rawRoles) || $rawRoles === []) {
                $problems[] = 'empty_roles:' . $sizeKey;
                continue;
            }

            $compiledRoles = [];
            $readinessInput = [];
            $seenRoleKeys = [];
            $roleSort = 0;

            foreach ($rawRoles as $rIdx => $rawRole) {
                if (!\is_array($rawRole)) {
                    $problems[] = 'invalid_role:' . $sizeKey . ':' . $rIdx;
                    continue;
                }
                $roleKey = strtolower(self::str($rawRole['role_key'] ?? null));
                $kind = strtolower(self::str($rawRole['kind'] ?? null));
                if (!preg_match('/^[a-z0-9_]{1,64}$/', $roleKey)) {
                    $problems[] = 'invalid_role_key:' . $sizeKey . ':' . $rIdx;
                    continue;
                }
                if (isset($seenRoleKeys[$roleKey])) {
                    $problems[] = 'duplicate_role_key:' . $sizeKey . ':' . $roleKey;
                    continue;
                }
                $seenRoleKeys[$roleKey] = true;

                if (!\in_array($kind, self::VALID_ROLE_KINDS, true)) {
                    $problems[] = 'invalid_role_kind:' . $sizeKey . ':' . $roleKey;
                    continue;
                }

                $qtyRaw = $rawRole['quantity'] ?? null;
                $quantity = \is_int($qtyRaw) ? $qtyRaw : 0;
                if (!\is_int($qtyRaw)) {
                    $problems[] = 'non_integer_quantity:' . $sizeKey . ':' . $roleKey;
                }

                $optional = ($rawRole['optional'] ?? false) === true;
                $needleMm = isset($rawRole['needle_mm']) && is_numeric($rawRole['needle_mm'])
                    ? (float) $rawRole['needle_mm']
                    : null;
                $needleLengthCm = isset($rawRole['needle_length_cm']) && \is_int($rawRole['needle_length_cm']) && $rawRole['needle_length_cm'] > 0
                    ? $rawRole['needle_length_cm']
                    : null;
                $sourcePage = isset($rawRole['source_page']) && \is_int($rawRole['source_page']) && $rawRole['source_page'] > 0
                    ? $rawRole['source_page']
                    : null;

                $optionIds = self::resolveRoleOptions(
                    $roleKey,
                    $kind,
                    $rawRole['option_product_ids'] ?? null,
                    $mainYarnId,
                    $contrastYarnId,
                    $needleProductIds,
                    $sizeKey,
                    $problems,
                );

                $compiledRoles[] = [
                    'key' => $roleKey,
                    'kind' => $kind,
                    'quantity' => $quantity,
                    'optional' => $optional,
                    'sort' => $roleSort++,
                    'needleMm' => $needleMm,
                    'needleLengthCm' => $needleLengthCm,
                    'optionProductIds' => $optionIds,
                    'sourcePage' => $sourcePage,
                ];
                $readinessInput[] = [
                    'key' => $roleKey,
                    'kind' => $kind,
                    'quantity' => $quantity,
                    'optional' => $optional,
                    'needleMm' => $needleMm,
                    'optionCount' => \count($optionIds),
                ];
            }

            foreach ($this->readiness->problems($readinessInput) as $rp) {
                $problems[] = $sizeKey . ':' . $rp;
            }
            $hasRequiredYarn = false;
            foreach ($compiledRoles as $compiledRole) {
                if (
                    $compiledRole['kind'] === 'yarn'
                    && !$compiledRole['optional']
                    && $compiledRole['quantity'] >= 1
                    && $compiledRole['optionProductIds'] !== []
                ) {
                    $hasRequiredYarn = true;
                    break;
                }
            }
            if (!$hasRequiredYarn) {
                $problems[] = $sizeKey . ':missing_required_yarn_role';
            }

            if ($patternKey !== '' && self::isHex64($sha256)) {
                $recipes[] = [
                    'recipe_key' => DraftRecipeKey::make($patternKey, $sha256, $sizeKey),
                    'pattern_key' => $patternKey,
                    'pattern_product_id' => $patternProductId,
                    'size_key' => $sizeKey,
                    'size_label' => $sizeLabel,
                    'sort' => $sort++,
                    'source_download_id' => $downloadId,
                    'source_sha256' => $sha256,
                    'source_languages' => $languages,
                    'roles' => $compiledRoles,
                ];
            }
        }

        $problems = array_values(array_unique($problems));

        return [
            'status' => $problems === [] ? 'ready' : 'blocked',
            'problems' => $problems,
            'languages' => $languages,
            'recipes' => $problems === [] ? $recipes : [],
        ];
    }

    /**
     * Merge newly extracted PDF custom fields into existing product customFields while
     * strictly preserving staff manual edits.
     *
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $extracted
     *
     * @return array{
     *   customFields: array<string, mixed>,
     *   action: 'preserved_manual_override'|'preserved_verified'|'merged_draft',
     *   updatedKeys: list<string>
     * }
     */
    public function mergeExtracted(array $existing, array $extracted): array
    {
        if (self::flag($existing[KitCustomFieldSchema::FIELD_MANUAL_OVERRIDE] ?? false)) {
            return [
                'customFields' => $existing,
                'action' => 'preserved_manual_override',
                'updatedKeys' => [],
            ];
        }

        if (($existing[KitCustomFieldSchema::FIELD_EXTRACTION_STATUS] ?? null) === KitCustomFieldSchema::STATUS_VERIFIED) {
            return [
                'customFields' => $existing,
                'action' => 'preserved_verified',
                'updatedKeys' => [],
            ];
        }

        $merged = $existing;
        $updatedKeys = [];

        $neverAutoEnable = [
            KitCustomFieldSchema::FIELD_ENABLED,
            KitCustomFieldSchema::FIELD_MANUAL_OVERRIDE,
        ];
        $preserveIfNonEmpty = [
            KitCustomFieldSchema::FIELD_PATTERN_KEY,
            KitCustomFieldSchema::FIELD_MAIN_YARN_PRODUCT_ID,
            KitCustomFieldSchema::FIELD_CONTRAST_YARN_PRODUCT_ID,
            KitCustomFieldSchema::FIELD_NEEDLE_PRODUCT_IDS,
        ];

        foreach (KitCustomFieldSchema::fieldNames() as $field) {
            if (!\array_key_exists($field, $extracted)) {
                continue;
            }
            if (\in_array($field, $neverAutoEnable, true)) {
                if (!\array_key_exists($field, $merged)) {
                    $merged[$field] = false;
                    $updatedKeys[] = $field;
                }
                continue;
            }
            if ($field === KitCustomFieldSchema::FIELD_EXTRACTION_STATUS) {
                $candidate = $extracted[$field] === KitCustomFieldSchema::STATUS_DRAFT
                    ? KitCustomFieldSchema::STATUS_DRAFT
                    : KitCustomFieldSchema::STATUS_NEEDS_REVIEW;
                if (($merged[$field] ?? null) !== $candidate) {
                    $merged[$field] = $candidate;
                    $updatedKeys[] = $field;
                }
                continue;
            }
            if (\in_array($field, $preserveIfNonEmpty, true) && self::hasValue($merged[$field] ?? null)) {
                continue;
            }
            if (($merged[$field] ?? null) !== $extracted[$field]) {
                $merged[$field] = $extracted[$field];
                $updatedKeys[] = $field;
            }
        }

        return [
            'customFields' => $merged,
            'action' => 'merged_draft',
            'updatedKeys' => $updatedKeys,
        ];
    }

    /**
     * Source of one yarn role of one existing recipe, taken from compile()
     * itself — the exact path sync uses, so every check that makes sync refuse the custom
     * fields refuses the shade refresh too (Codex rounds 1-3: no hand-copied subset):
     * the compiled quantity (the skein count the role would carry) plus the source option
     * product IDs, so the refresher can compare the saved role against the draft.
     *
     * $verifiedSource is built from the recipe's own stored source (download id + PDF sha), so
     * a pattern whose custom fields now describe another PDF compiles to another recipe_key and
     * is skipped. Returns null unless compile() is `ready`, contains this recipe_key and the
     * role is a yarn role.
     *
     * @param array<string, mixed> $customFields
     * @param array<string, mixed> $verifiedSource same shape as compile()
     *
     * @return array{quantity: int, optionProductIds: list<string>}|null
     */
    public function yarnRoleSourceOptions(array $customFields, array $verifiedSource, string $recipeKey, string $roleKey): ?array
    {
        $compiled = $this->compile($customFields, $verifiedSource);
        if ($compiled['status'] !== 'ready') {
            return null;
        }
        foreach ($compiled['recipes'] as $recipe) {
            if ($recipe['recipe_key'] !== $recipeKey) {
                continue;
            }
            foreach ($recipe['roles'] as $role) {
                if ($role['key'] === $roleKey) {
                    return $role['kind'] === 'yarn'
                        ? ['quantity' => (int) $role['quantity'], 'optionProductIds' => $role['optionProductIds']]
                        : null;
                }
            }
        }

        return null;
    }

    /**
     * @param list<string> $problems
     *
     * @return list<string>
     */
    private static function resolveRoleOptions(
        string $roleKey,
        string $kind,
        mixed $explicitOptions,
        ?string $mainYarnId,
        ?string $contrastYarnId,
        array $needleProductIds,
        string $sizeKey,
        array &$problems,
    ): array {
        if ($explicitOptions !== null) {
            return self::parseHex32List($explicitOptions, 'invalid_option_product_id:' . $sizeKey . ':' . $roleKey, $problems);
        }
        if ($kind === 'yarn') {
            if ($roleKey === 'main' && $mainYarnId !== null) {
                return [$mainYarnId];
            }
            if ($roleKey === 'contrast' && $contrastYarnId !== null) {
                return [$contrastYarnId];
            }
            // Multi-colour yoke roles (contrast_1..contrast_N) bind to contrast picker, or main yarn when same yarn line
            if (preg_match('/^contrast_[1-9][0-9]*$/', $roleKey)) {
                $bound = $contrastYarnId ?? $mainYarnId;
                if ($bound !== null) {
                    return [$bound];
                }
            }
        }
        if ($kind === 'needle' && $needleProductIds !== []) {
            return $needleProductIds;
        }

        return [];
    }

    /**
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function parseLanguages(mixed $value): array
    {
        $raw = self::str($value);
        if ($raw === '') {
            return [[], ['missing_source_languages']];
        }
        $codes = [];
        $problems = [];
        foreach (explode(',', $raw) as $part) {
            $code = strtolower(trim($part));
            if ($code === '') {
                continue;
            }
            if (!\in_array($code, self::VALID_LANGUAGES, true)) {
                $problems[] = 'invalid_source_language:' . $code;
                continue;
            }
            if (!\in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }
        if ($codes === [] && $problems === []) {
            $problems[] = 'missing_source_languages';
        }

        return [$codes, $problems];
    }

    /** @param list<string> $problems */
    private static function nullableHex32(mixed $value, string $errorCode, array &$problems): ?string
    {
        $s = strtolower(self::str($value));
        if ($s === '') {
            return null;
        }
        if (!self::isHex32($s)) {
            $problems[] = $errorCode;

            return null;
        }

        return $s;
    }

    /**
     * @param list<string> $problems
     *
     * @return list<string>
     */
    private static function parseHex32List(mixed $value, string $errorCode, array &$problems): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        if (!\is_array($value)) {
            $problems[] = $errorCode;

            return [];
        }
        $out = [];
        foreach ($value as $item) {
            $s = strtolower(self::str($item));
            if (!self::isHex32($s)) {
                $problems[] = $errorCode;
                continue;
            }
            if (!\in_array($s, $out, true)) {
                $out[] = $s;
            }
        }

        return $out;
    }

    private static function hasValue(mixed $value): bool
    {
        if (\is_string($value)) {
            return trim($value) !== '';
        }
        if (\is_array($value)) {
            return $value !== [];
        }

        return $value !== null;
    }

    private static function str(mixed $value): string
    {
        return \is_string($value) ? trim($value) : '';
    }

    private static function isHex32(string $value): bool
    {
        return (bool) preg_match('/^[0-9a-f]{32}$/', $value);
    }

    private static function isHex64(string $value): bool
    {
        return (bool) preg_match('/^[0-9a-f]{64}$/', $value);
    }

    /** Shopware stores a registered bool custom field written through the Admin API as 1, not true. */
    private static function flag(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1';
    }
}
