<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Command;

use Doctrine\DBAL\Connection;
use Hollywool\KnittingKits\Import\PatternImportPreflight;
use Hollywool\KnittingKits\Kit\KitCustomFieldRecipeMapper;
use Hollywool\KnittingKits\Kit\KitCustomFieldSchema;
use Hollywool\KnittingKits\Kit\NeedleDimensionResolver;
use Hollywool\KnittingKits\Kit\NeedleMatcher;
use League\Flysystem\FilesystemOperator;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Compiles verified Shopware Admin Custom Fields (`hollywool_kit_*`) on active digital pattern
 * products into `hollywool_kit_recipe`, `hollywool_kit_recipe_role`, and
 * `hollywool_kit_recipe_role_option`.
 *
 * Dry-run by default: pass `--apply` to persist ready, preflight-verified recipes as
 * inactive drafts (`active = 0`). Never activates drafts and never modifies or
 * deactivates an already-published (`active = 1`) revision or its roles/options;
 * publishing stays the explicit `hollywool:kit:publish` step.
 */
#[AsCommand(
    name: 'hollywool:kit:sync-custom-fields',
    description: 'Dry-run or apply verified product Custom Fields into hollywool_kit_recipe tables',
)]
final class SyncCustomFieldRecipesCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
        private readonly FilesystemOperator $privateFilesystem,
        private readonly PatternImportPreflight $preflight,
        private readonly KitCustomFieldRecipeMapper $mapper,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('product', null, InputOption::VALUE_REQUIRED, 'Optional single parent product id (hex)')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Write compiled ready recipes to hollywool_kit_recipe tables (dry-run by default)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $singleProduct = $input->getOption('product');
        if (\is_string($singleProduct) && $singleProduct !== '') {
            $singleProduct = strtolower(trim($singleProduct));
            if (!Uuid::isValid($singleProduct)) {
                $output->writeln('<error>invalid_product_id</error>');

                return Command::INVALID;
            }
        } else {
            $singleProduct = null;
        }
        $apply = (bool) $input->getOption('apply');

        $sql = 'SELECT LOWER(HEX(p.id)) AS id, p.product_number, p.active, p.states, pt.custom_fields
                FROM product p
                JOIN product_translation pt
                  ON pt.product_id = p.id
                 AND pt.product_version_id = p.version_id
                 AND pt.language_id = UNHEX(:lang)
                WHERE p.version_id = UNHEX(:ver)
                  AND p.parent_id IS NULL
                  AND pt.custom_fields IS NOT NULL';
        $params = [
            'lang' => Defaults::LANGUAGE_SYSTEM,
            'ver' => Defaults::LIVE_VERSION,
        ];
        if ($singleProduct !== null) {
            $sql .= ' AND p.id = UNHEX(:pid)';
            $params['pid'] = $singleProduct;
        }

        $rows = $this->connection->fetchAllAssociative($sql, $params);
        $summary = ['checked' => 0, 'ready' => 0, 'blocked' => 0, 'applied' => 0, 'items' => []];

        foreach ($rows as $row) {
            $cf = \is_string($row['custom_fields']) ? json_decode($row['custom_fields'], true) : null;
            if (!\is_array($cf) || !\array_key_exists(KitCustomFieldSchema::FIELD_PATTERN_KEY, $cf)) {
                continue;
            }
            ++$summary['checked'];
            $productId = (string) $row['id'];
            $isDownload = \is_string($row['states']) && str_contains($row['states'], 'is-download');
            $downloadRows = $this->fetchDownloads($productId);

            $attachedIds = array_column($downloadRows, 'id');
            $pathsById = array_column($downloadRows, 'path', 'id');
            $selectedDownloadId = strtolower(trim((string) ($cf[KitCustomFieldSchema::FIELD_SOURCE_DOWNLOAD_ID] ?? '')));

            $actualShaById = [];
            if ($selectedDownloadId !== '' && isset($pathsById[$selectedDownloadId])) {
                try {
                    $inspect = $this->preflight->inspect(
                        ['kind' => 'pattern', 'type' => $isDownload ? 'digital' : 'physical', 'parent' => true],
                        array_map(static fn (array $r): array => ['id' => $r['id'], 'mime' => $r['mime'], 'private' => $r['private']], $downloadRows),
                        $selectedDownloadId,
                        fn (string $id) => $this->privateFilesystem->readStream($pathsById[$id]),
                    );
                    if (($inspect['status'] ?? '') === 'fingerprinted' && \is_string($inspect['sha256'] ?? null)) {
                        $actualShaById[$selectedDownloadId] = $inspect['sha256'];
                    }
                } catch (\Throwable) {
                    // Preflight failure leaves $actualShaById empty so mapper blocks cleanly.
                }
            }

            $compiled = $this->mapper->compile($cf, [
                'pattern_product_id' => $productId,
                'product_active' => (int) $row['active'] === 1,
                'product_version_id' => Defaults::LIVE_VERSION,
                'attached_download_ids' => $attachedIds,
                'actual_download_sha256_by_id' => $actualShaById,
            ]);

            if ($compiled['status'] !== 'ready') {
                ++$summary['blocked'];
                $summary['items'][] = [
                    'productNumber' => (string) $row['product_number'],
                    'status' => 'blocked',
                    'problems' => $compiled['problems'],
                ];
                continue;
            }

            $roleResolution = $this->resolveRoleOptions($compiled['recipes']);
            if ($roleResolution['problems'] !== []) {
                ++$summary['blocked'];
                $summary['items'][] = [
                    'productNumber' => (string) $row['product_number'],
                    'status' => 'blocked',
                    'problems' => $roleResolution['problems'],
                ];
                continue;
            }
            $recipesToPersist = $roleResolution['recipes'];

            $collisionProblems = $this->checkRecipeKeyCollisions($recipesToPersist);
            if ($collisionProblems !== []) {
                ++$summary['blocked'];
                $summary['items'][] = [
                    'productNumber' => (string) $row['product_number'],
                    'status' => 'blocked',
                    'problems' => $collisionProblems,
                ];
                continue;
            }

            $persistResult = null;
            if ($apply) {
                try {
                    $persistResult = $this->persistRecipes($recipesToPersist);
                    ++$summary['applied'];
                } catch (\RuntimeException $e) {
                    ++$summary['blocked'];
                    $summary['items'][] = [
                        'productNumber' => (string) $row['product_number'],
                        'status' => 'blocked',
                        'problems' => [$e->getMessage()],
                    ];
                    continue;
                }
            }
            ++$summary['ready'];
            $item = [
                'productNumber' => (string) $row['product_number'],
                'status' => $apply ? 'applied' : 'ready_dry_run',
                'recipeCount' => \count($recipesToPersist),
            ];
            if ($persistResult !== null && $persistResult['skippedPublished'] !== []) {
                $item['skippedPublished'] = $persistResult['skippedPublished'];
            }
            $summary['items'][] = $item;
        }

        $output->writeln(json_encode($summary, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: '{}');

        return Command::SUCCESS;
    }

    /** @return list<array{id: string, mime: ?string, private: bool, path: string}> */
    private function fetchDownloads(string $productId): array
    {
        return array_map(
            static fn (array $r): array => [
                'id' => (string) $r['id'],
                'mime' => $r['mime_type'] !== null ? (string) $r['mime_type'] : null,
                'private' => (int) $r['private'] === 1,
                'path' => (string) $r['path'],
            ],
            $this->connection->fetchAllAssociative(
                'SELECT LOWER(HEX(d.id)) AS id, m.mime_type, m.private, m.path
                 FROM product_download d
                 JOIN media m ON m.id = d.media_id
                 WHERE d.product_id = UNHEX(:id) AND d.product_version_id = UNHEX(:ver)',
                ['id' => $productId, 'ver' => Defaults::LIVE_VERSION],
            ),
        );
    }

    /**
     * Read-only preflight check for recipe_key ownership collisions (used in dry-run and before apply).
     *
     * @param list<array<string, mixed>> $recipes
     *
     * @return list<string>
     */
    public function checkRecipeKeyCollisions(array $recipes): array
    {
        $problems = [];
        foreach ($recipes as $recipe) {
            $ownerProductId = strtolower((string) $recipe['pattern_product_id']);
            $sourceSha = strtolower((string) $recipe['source_sha256']);
            $sizeKey = (string) $recipe['size_key'];
            $byKey = $this->connection->fetchAssociative(
                'SELECT LOWER(HEX(id)) AS id, LOWER(HEX(pattern_product_id)) AS pattern_product_id,
                        LOWER(source_sha256) AS source_sha256, size_key
                 FROM hollywool_kit_recipe
                 WHERE recipe_key = :key
                 LIMIT 1',
                ['key' => $recipe['recipe_key']],
            );
            if ($byKey !== false) {
                $sameRow = strtolower((string) ($byKey['pattern_product_id'] ?? '')) === $ownerProductId
                    && strtolower((string) ($byKey['source_sha256'] ?? '')) === $sourceSha
                    && (string) ($byKey['size_key'] ?? '') === $sizeKey;
                if (!$sameRow) {
                    $problems[] = sprintf(
                        'recipe_key_collision:%s:owned_by:%s',
                        (string) $recipe['recipe_key'],
                        (string) ($byKey['pattern_product_id'] ?? 'unknown'),
                    );
                }
            }
        }

        return $problems;
    }

    /**
     * @param list<array<string, mixed>> $recipes
     *
     * @return array{inserted: int, updated: int, skippedPublished: list<string>}
     */
    public function persistRecipes(array $recipes): array
    {
        $result = ['inserted' => 0, 'updated' => 0, 'skippedPublished' => []];

        $this->connection->transactional(function (Connection $conn) use ($recipes, &$result): void {
            foreach ($recipes as $recipe) {
                $ownerProductId = strtolower((string) $recipe['pattern_product_id']);
                $sourceSha = strtolower((string) $recipe['source_sha256']);
                $existing = $conn->fetchAssociative(
                    'SELECT LOWER(HEX(id)) AS id, revision, active
                     FROM hollywool_kit_recipe
                     WHERE pattern_product_id = UNHEX(:product) AND source_sha256 = :sha AND size_key = :size
                     LIMIT 1 FOR UPDATE',
                    ['product' => $ownerProductId, 'sha' => $sourceSha, 'size' => $recipe['size_key']],
                );

                $byKey = $conn->fetchAssociative(
                    'SELECT LOWER(HEX(id)) AS id, LOWER(HEX(pattern_product_id)) AS pattern_product_id, revision, active
                     FROM hollywool_kit_recipe
                     WHERE recipe_key = :key
                     LIMIT 1 FOR UPDATE',
                    ['key' => $recipe['recipe_key']],
                );
                if ($byKey !== false && ($existing === false || strtolower((string) $byKey['id']) !== strtolower((string) $existing['id']))) {
                    throw new \RuntimeException(sprintf(
                        'recipe_key_collision:%s:owned_by:%s',
                        (string) $recipe['recipe_key'],
                        (string) ($byKey['pattern_product_id'] ?? 'unknown'),
                    ));
                }

                if ($existing !== false && (int) $existing['active'] === 1) {
                    // Never modify or deactivate a currently published revision or its roles/options.
                    $result['skippedPublished'][] = (string) $recipe['recipe_key'];
                    continue;
                }

                if ($existing !== false) {
                    $recipeId = (string) $existing['id'];
                    $affected = $conn->executeStatement(
                        'UPDATE hollywool_kit_recipe
                         SET recipe_key = :key, pattern_key = :pattern, size_label = :label, sort = :sort,
                             revision = :rev, active = 0, source_sha256 = :sha,
                             source_download_id = UNHEX(:download), updated_at = UTC_TIMESTAMP(3)
                         WHERE id = UNHEX(:id) AND pattern_product_id = UNHEX(:product) AND active = 0',
                        [
                            'id' => $recipeId,
                            'product' => $ownerProductId,
                            'key' => $recipe['recipe_key'],
                            'pattern' => $recipe['pattern_key'],
                            'label' => $recipe['size_label'],
                            'sort' => $recipe['sort'],
                            'rev' => ((int) $existing['revision']) + 1,
                            'sha' => $recipe['source_sha256'],
                            'download' => $recipe['source_download_id'],
                        ],
                    );
                    if ((int) $affected === 0) {
                        $result['skippedPublished'][] = (string) $recipe['recipe_key'];
                        continue;
                    }
                    $conn->executeStatement(
                        'DELETE FROM hollywool_kit_recipe_role WHERE recipe_id = UNHEX(:id)',
                        ['id' => $recipeId],
                    );
                    ++$result['updated'];
                } else {
                    $recipeId = Uuid::randomHex();
                    $conn->executeStatement(
                        'INSERT INTO hollywool_kit_recipe
                           (id, recipe_key, pattern_product_id, size_key, size_label, pattern_key,
                            sort, revision, active, source_sha256, source_download_id, created_at)
                         VALUES (UNHEX(:id), :key, UNHEX(:product), :size, :label, :pattern,
                                 :sort, 1, 0, :sha, UNHEX(:download), UTC_TIMESTAMP(3))',
                        [
                            'id' => $recipeId,
                            'key' => $recipe['recipe_key'],
                            'product' => $recipe['pattern_product_id'],
                            'size' => $recipe['size_key'],
                            'label' => $recipe['size_label'],
                            'pattern' => $recipe['pattern_key'],
                            'sort' => $recipe['sort'],
                            'sha' => $recipe['source_sha256'],
                            'download' => $recipe['source_download_id'],
                        ],
                    );
                    ++$result['inserted'];
                }

                foreach ($recipe['roles'] as $role) {
                    $roleId = Uuid::randomHex();
                    $conn->executeStatement(
                        'INSERT INTO hollywool_kit_recipe_role
                           (id, recipe_id, role_key, kind, quantity, optional, sort, needle_mm, needle_length_cm)
                         VALUES (UNHEX(:id), UNHEX(:recipe), :key, :kind, :qty, :opt, :sort, :mm, :len)',
                        [
                            'id' => $roleId,
                            'recipe' => $recipeId,
                            'key' => $role['key'],
                            'kind' => $role['kind'],
                            'qty' => $role['quantity'],
                            'opt' => $role['optional'] ? 1 : 0,
                            'sort' => $role['sort'],
                            'mm' => $role['needleMm'],
                            'len' => $role['needleLengthCm'],
                        ],
                    );

                    if (($role['kind'] ?? '') === 'needle' && isset($role['resolvedOptions']) && \is_array($role['resolvedOptions'])) {
                        foreach ($role['resolvedOptions'] as $opt) {
                            $conn->executeStatement(
                                'INSERT IGNORE INTO hollywool_kit_recipe_role_option (id, role_id, product_id, needle_mm, needle_length_cm)
                                 VALUES (UNHEX(:id), UNHEX(:role), UNHEX(:prod), :mm, :len)',
                                [
                                    'id' => Uuid::randomHex(),
                                    'role' => $roleId,
                                    'prod' => $opt['productId'],
                                    'mm' => $opt['mm'],
                                    'len' => $opt['length'],
                                ],
                            );
                        }
                    } else {
                        $optionIds = (isset($role['resolvedOptionProductIds']) && \is_array($role['resolvedOptionProductIds']))
                            ? $role['resolvedOptionProductIds']
                            : $this->expandOptionProductIds($conn, $role['optionProductIds']);
                        foreach ($optionIds as $optProductId) {
                            $conn->executeStatement(
                                'INSERT IGNORE INTO hollywool_kit_recipe_role_option (id, role_id, product_id)
                                 VALUES (UNHEX(:id), UNHEX(:role), UNHEX(:prod))',
                                ['id' => Uuid::randomHex(), 'role' => $roleId, 'prod' => $optProductId],
                            );
                        }
                    }
                }
            }
        });

        return $result;
    }

    /**
     * Resolves every role's optionProductIds to live sellable leaf variants (and verified needle
     * dimensions for needle roles). Shared by dry-run readiness and `--apply` persistence.
     *
     * @param list<array<string, mixed>> $recipes
     *
     * @return array{recipes: list<array<string, mixed>>, problems: list<string>}
     */
    public function resolveRoleOptions(array $recipes): array
    {
        $matcher = new NeedleMatcher();
        $problems = [];
        $updatedRecipes = [];

        foreach ($recipes as $recipe) {
            $updatedRoles = [];
            foreach ($recipe['roles'] as $role) {
                $variantIds = $this->expandOptionProductIds($this->connection, $role['optionProductIds']);
                if ($variantIds === []) {
                    $problems[] = sprintf(
                        'role_no_sellable_variants:%s:%s',
                        (string) $recipe['recipe_key'],
                        (string) $role['key'],
                    );
                }

                if (($role['kind'] ?? '') !== 'needle') {
                    $role['resolvedOptionProductIds'] = $variantIds;
                    $updatedRoles[] = $role;
                    continue;
                }

                $resolvedOptions = [];
                $unresolvedIds = [];

                foreach ($variantIds as $variantId) {
                    $dims = $this->fetchNeedleDimensions($variantId);
                    if ($dims['mm'] === null) {
                        $unresolvedIds[] = $variantId;
                    }
                    $resolvedOptions[] = [
                        'productId' => $variantId,
                        'mm' => $dims['mm'],
                        'length' => $dims['length'],
                    ];
                }

                if ($unresolvedIds !== []) {
                    $problems[] = sprintf(
                        'needle_dimensions_unresolved:%s:%s',
                        (string) $role['key'],
                        implode(',', $unresolvedIds),
                    );
                }

                $req = [
                    'mm' => $role['needleMm'] !== null ? (float) $role['needleMm'] : null,
                    'length' => $role['needleLengthCm'] !== null ? (int) $role['needleLengthCm'] : null,
                ];
                $matchedIds = $matcher->match($req, $resolvedOptions);
                if ($matchedIds === []) {
                    $problems[] = sprintf(
                        'needle_no_matching_variant:%s:%s',
                        (string) $recipe['recipe_key'],
                        (string) $role['key'],
                    );
                }

                // Persist only exact-match needle variants so the cart allowlist matches the kit page.
                $matchedSet = array_fill_keys($matchedIds, true);
                $role['resolvedOptions'] = array_values(array_filter(
                    $resolvedOptions,
                    static fn (array $opt): bool => isset($matchedSet[$opt['productId']]),
                ));
                $updatedRoles[] = $role;
            }
            $recipe['roles'] = $updatedRoles;
            $updatedRecipes[] = $recipe;
        }

        return ['recipes' => $updatedRecipes, 'problems' => array_values(array_unique($problems))];
    }

    /**
     * @param list<array<string, mixed>> $recipes
     *
     * @return array{recipes: list<array<string, mixed>>, problems: list<string>}
     */
    public function resolveNeedleOptions(array $recipes): array
    {
        return $this->resolveRoleOptions($recipes);
    }

    /** @return array{mm: ?float, length: ?int} */
    private function fetchNeedleDimensions(string $variantId): array
    {
        $labels = $this->connection->fetchFirstColumn(
            'SELECT pgot.name
             FROM product_option po
             JOIN property_group_option_translation pgot
               ON pgot.property_group_option_id = po.property_group_option_id
              AND pgot.language_id = UNHEX(:lang)
             WHERE po.product_id = UNHEX(:id) AND po.product_version_id = UNHEX(:ver)
             UNION
             SELECT pgot.name
             FROM product_property pp
             JOIN property_group_option_translation pgot
               ON pgot.property_group_option_id = pp.property_group_option_id
              AND pgot.language_id = UNHEX(:lang)
             WHERE pp.product_id = UNHEX(:id) AND pp.product_version_id = UNHEX(:ver)',
            [
                'id' => $variantId,
                'ver' => Defaults::LIVE_VERSION,
                'lang' => Defaults::LANGUAGE_SYSTEM,
            ],
        );

        $name = $this->connection->fetchOne(
            'SELECT COALESCE(pt.name, ppt.name)
             FROM product p
             LEFT JOIN product_translation pt
               ON pt.product_id = p.id AND pt.product_version_id = p.version_id AND pt.language_id = UNHEX(:lang)
             LEFT JOIN product_translation ppt
               ON ppt.product_id = p.parent_id AND ppt.product_version_id = p.version_id AND ppt.language_id = UNHEX(:lang)
             WHERE p.id = UNHEX(:id) AND p.version_id = UNHEX(:ver)
             LIMIT 1',
            [
                'id' => $variantId,
                'ver' => Defaults::LIVE_VERSION,
                'lang' => Defaults::LANGUAGE_SYSTEM,
            ],
        );

        return NeedleDimensionResolver::parseFromProductData(
            array_values(array_filter(array_map(static fn (mixed $v): string => (string) $v, $labels), static fn (string $s): bool => $s !== '')),
            \is_string($name) ? $name : null,
        );
    }

    /**
     * Resolve product IDs to live sellable leaf variants:
     * - missing UUID -> omitted
     * - parent product (child_count > 0) -> only its effectively active live children (COALESCE(child.active, parent.active) = 1)
     * - leaf product -> only if active = 1 or (active IS NULL and parent.active = 1)
     *
     * @param list<string> $productIds
     *
     * @return list<string>
     */
    private function expandOptionProductIds(Connection $conn, array $productIds): array
    {
        $expanded = [];
        foreach ($productIds as $pid) {
            $product = $conn->fetchAssociative(
                'SELECT LOWER(HEX(p.id)) AS id, p.active, p.child_count, parent.active AS parent_active
                 FROM product p
                 LEFT JOIN product parent ON parent.id = p.parent_id AND parent.version_id = p.version_id
                 WHERE p.id = UNHEX(:pid) AND p.version_id = UNHEX(:ver)
                 LIMIT 1',
                ['pid' => $pid, 'ver' => Defaults::LIVE_VERSION],
            );
            if ($product === false) {
                continue;
            }
            if ((int) ($product['child_count'] ?? 0) > 0) {
                $children = $conn->fetchFirstColumn(
                    'SELECT LOWER(HEX(c.id))
                     FROM product c
                     JOIN product parent ON parent.id = c.parent_id AND parent.version_id = c.version_id
                     WHERE c.parent_id = UNHEX(:pid) AND c.version_id = UNHEX(:ver)
                       AND COALESCE(c.active, parent.active) = 1',
                    ['pid' => $pid, 'ver' => Defaults::LIVE_VERSION],
                );
                foreach ($children as $cid) {
                    $expanded[] = (string) $cid;
                }
            } else {
                $effectiveActive = $product['active'] !== null
                    ? (int) $product['active'] === 1
                    : (int) ($product['parent_active'] ?? 0) === 1;
                if ($effectiveActive) {
                    $expanded[] = (string) $product['id'];
                }
            }
        }

        return array_values(array_unique($expanded));
    }
}
