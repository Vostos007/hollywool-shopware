<?php declare(strict_types=1);

/**
 * Self-test for KitShadeRefresher (hollywool:kit:refresh-shades / scheduled shade task):
 * a newly published child of a yarn parent is appended to the role options with the
 * add-option column defaults and one revision bump inside a FOR UPDATE transaction;
 * a repeated run writes nothing; a curated leaf source is never extended; needle
 * roles are untouched; dry-run writes nothing; nothing is ever deleted or deactivated;
 * one failing recipe does not stop the others.
 *
 * Split into three groups for CI (--group=a|b|c, one wrapper case each with its own
 * 60 s timeout: the whole file in one process measures fixture photos for ~35 s and
 * overran the timeout on a loaded runner): a - sections 1-19 plus 33-36, the apply
 * contract, the colour decisions and the role source guard of PR #2423 (a saved role
 * that diverged from its draft is never extended; driven through
 * KitShadeRefreshTaskHandler::run() for the scheduled background path, so the runner
 * stubs the ScheduledTaskHandler parent; sections 34-36 - the review rework: the
 * mid-flight leaf-list swap, parents with and without candidates); b - sections 20-27, line calibration and the run budget;
 * c - sections 28-32, the write-path races and the traversal rotation. Without
 * --group all groups run in this one process; the groups share only the boot below
 * (stubs, ids, builders, fixtures), the section bodies are included from
 * KitShadeRefresherSelfTestGroup{A,B,C}.php.
 *
 * A shade held for a missing try-on colour is measured (real ShadeColourMeter on fixture
 * photos, stub loader/repository/cache): a publishable measurement is written through the
 * DAL and added in the same run; needs_review or an existing value in any translation holds
 * it without a write; a variant without its own cover is never measured; a dry run only
 * reports "would write"; the 20-measure budget defers the rest; verifyColours re-measures
 * stored values read-only.
 *
 * Review round 1: the DAL update carries a 32-hex id (binary ids fail the stub loudly);
 * the value-exists check and the write are one product-row-locked transaction, so a value
 * that appears while the photo is measured (beforeTransaction) wins and nothing is written;
 * held outcomes are remembered in a stub cache.object pool, so 20 needs_review shades do
 * not eat the second run's budget and a new photo is measured again; the verify-colours
 * LIMIT is an integer literal in the SQL (a bound :lim fails the stub loudly).
 *
 * Line calibration (round 2): a colour is written only on a calibrated line - at
 * least three accounted brothers within 1.0 (median) and 2.0 (max) of their stored
 * colours, the raw distances compared and rounded only for the report. A Shima-like
 * line (median 6) holds the shade as line_mismatch without spending the shade's own
 * measurement; two brothers hold as line_uncalibrated; median-only (1.5, and 1.004)
 * and max-only (3.0, and 2.004) mismatches pin each threshold on both sides of the
 * rounding; the verdict is memoised per run only (no cross-run cache: a line is
 * recalibrated by every run that needs it); the run budget is 40 measurements
 * (shades plus calibration) with 20 writes, checked inside one measure function
 * before every single photo (V defers when its own line's calibration fills the
 * budget: exactly 40 photos loaded); verify-colours reports the per-line breakdown.
 *
 * Review round 2, write path: the stub Connection models InnoDB consistent reads -
 * a plain SELECT inside an open transaction serves the pre-transaction snapshot, a
 * locking read (FOR UPDATE) serves the latest committed state - so a concurrent
 * colour write is invisible to a plain read under the product row lock and the
 * refresher must read the translations blocking (FOR UPDATE) to see it. After the
 * DAL update the same transaction re-reads the translations: a DAL that returns
 * without persisting (a stub repository without onUpdate) rolls back and holds the
 * shade as write_failed instead of adding a colourless variant to the recipe.
 *
 * Review round 3, cover re-read: the same snapshot model applies to the cover path
 * (a cover swapped by beforeTransaction is visible only to a FOR UPDATE read), and
 * a colour measured from the old photo is never written over a swapped cover - the
 * shade is held as cover_changed and the next run measures the new photo. Review
 * round 3, rotation: the recipe traversal start rotates one recipe per 6-hour slot
 * (floor($now / 21600) % N, $now injectable), so eight mismatched lines burning the
 * whole 40-measure budget cannot starve an eligible ninth line in every run: in one
 * of the slots it is traversed first and written, and over N slots every recipe is
 * first at least once.
 *
 * Review round 4, cover fingerprint: the photo's identity is the media row's path
 * PLUS uploaded_at/updated_at/file_size, not the path alone. A media replace at
 * the SAME path (beforeTransaction bumps only the fingerprint columns) must hold
 * the shade as cover_changed like a path swap does - the stale colour never
 * reaches the product or the recipe, and the next run measures the new photo. The
 * stub Connection refuses a cover query that forgets a fingerprint column; a
 * held verdict is keyed by the fingerprint, so a replaced photo is measured anew.
 *
 * Review round 5, content hash: the fingerprint compares only the media row, so a
 * file replaced at the same path WITH the media row untouched (beforeTransaction
 * swaps only the loader fixture's bytes for the path, the path and fingerprint
 * columns stay identical - the reviewer's round-5 run) must hold the shade as
 * cover_changed too. The stub loader answers a content hash derived from the
 * fixture bytes it currently holds at the path, both in loadByMediaPath (the
 * 'sha256' key rides along, like the real loader's hash of the read bytes) and in
 * contentHash(), so a bytes swap changes it and an unchanged fixture keeps it
 * stable. The hash check runs under the write lock after the cheap fingerprint
 * cutoff; the negative run removes the hash compare and sees the stale colour
 * written (rc=1), then restores it.
 *
 * Review rework of #2423 (the return of PR #2423): the stub Connection models InnoDB
 * consistent reads for the pattern product's custom fields too (a plain read inside
 * an open transaction serves the pre-transaction snapshot, a locking read the latest
 * committed state), so the fresh draft re-read inside the append transaction is only
 * correct as SELECT ... FOR UPDATE - taken after the recipe row lock (33f). The
 * transaction repeat inserts only candidates that are still active children of the
 * fresh compile's parent sources: a parent replaced by an explicit leaf list at the
 * same skein count inserts nothing and bumps no revision (34). The representation
 * check runs only for parent sources with candidates: a parent whose children are
 * all inactive and unsaved blocks nothing (35), and a parent with an active new child
 * and nothing saved blocks only its own candidates - no measurement, no colour, no
 * option for them - while the represented parent's new shade is still appended, the
 * skip counted once per run (36).
 */

namespace Doctrine\DBAL {
    if (!class_exists(Connection::class)) {
        class Connection
        {
            /** @var list<array<string, mixed>> recipe rows as the listing query returns them */
            public array $recipes = [];
            /** @var array<string, list<array{id: string, role_key: string, kind: string, quantity: int}>> */
            public array $rolesByRecipe = [];
            /** recipe id whose roles query fails (error-resilience fixture) */
            public ?string $rolesQueryFailureFor = null;
            /** @var array<string, string> pattern product id => custom fields JSON */
            public array $customFieldsByProduct = [];
            /** @var array<string, list<array{lang: string, shade_oklab: ?string, no_fields: int}>> variant => translation rows; absent = measured in the system language */
            public array $translationsByVariant = [];
            /** @var array<string, list<array{lang: string, shade_oklab: ?string, no_fields: int}>>|null translations snapshot while a transaction is open (InnoDB: plain reads serve it, locking reads see the live state) */
            public ?array $translationSnapshot = null;
            /** @var array<string, ?string>|null cover snapshot while a transaction is open (InnoDB: plain reads serve it, locking reads see the live state) */
            public ?array $coverSnapshot = null;
            /** @var array<string, string>|null pattern-product custom-fields snapshot while a transaction is open (InnoDB: plain reads serve it, locking reads see the live state; review rework of #2423: the fresh draft read inside the append transaction must be FOR UPDATE) */
            public ?array $customFieldsSnapshot = null;
            /** @var array<string, string|array<string, string>|null> variant => cover: a plain path (fingerprint defaults) or [path, uploaded_at, updated_at, file_size] overrides (round 4: a media replace at the same path) */
            public array $coverByVariant = [];
            /** @var list<array{pid: string, saved: string}> rows returned by the verify-colours listing */
            public array $verifyRows = [];
            /** @var array<string, list<array{id: string, saved: string, media_path: string}>> parent id => line-calibration brother rows (live children with a stored colour and their own cover) */
            public array $lineSiblingsByParent = [];
            public bool $patternActive = true;
            /** @var array<string, list<array{color_hex: ?string}>> variant => option rows */
            public array $optionHexByVariant = [];
            /** @var (callable(self): void)|null runs inside transactional() before the body: a concurrent writer */
            public $beforeTransaction = null;
            /** @var list<string> variant ids whose product row was locked FOR UPDATE by a shade write */
            public array $productLocks = [];
            /** @var list<string> variant ids whose product row is gone when the write tries to lock it */
            public array $productsMissingForUpdate = [];
            /** @var array<string, array{id: string, active: ?int, child_count: int, parent_active?: ?int}> */
            public array $productsById = [];
            /** @var array<string, list<array{id: string, active: ?int}>> */
            public array $childrenRowsByParent = [];
            /** @var array<string, list<string>> role id => existing option product ids */
            public array $optionsByRole = [];
            /** @var array<string, array{id: string}> recipe id => row for the FOR UPDATE lock */
            public array $recipesForUpdate = [];
            /** @var array<string, int> recipe id => revision */
            public array $revisionByRecipe = [];
            /** @var list<array{sql: string, params: array<string, mixed>}> */
            public array $statements = [];
            /** @var list<array{kind: string, sql: string, params: array<string, mixed>}> */
            public array $log = [];
            public int $transactionalCalls = 0;

            public function transactional(callable $func): mixed
            {
                // InnoDB consistent reads: a plain SELECT inside the transaction serves
                // the snapshot taken when it opened; a locking read (FOR UPDATE) serves
                // the latest committed state. The snapshots are taken before
                // beforeTransaction, so a concurrent write (a human saving a colour
                // while the photo is measured, or a draft save landing while the recipe
                // is being appended) is invisible to plain reads under the
                // transaction and visible to locking ones - the race the write path
                // closes with FOR UPDATE on the translations, and the append path with
                // FOR UPDATE on the pattern product's product_translation row.
                $this->translationSnapshot = $this->translationsByVariant;
                $this->coverSnapshot = $this->coverByVariant;
                $this->customFieldsSnapshot = $this->customFieldsByProduct;
                if ($this->beforeTransaction !== null) {
                    ($this->beforeTransaction)($this);
                }
                ++$this->transactionalCalls;

                try {
                    return $func($this);
                } finally {
                    $this->translationSnapshot = null;
                    $this->coverSnapshot = null;
                    $this->customFieldsSnapshot = null;
                }
            }

            /**
             * @param array<string, mixed> $params
             * @return list<array<string, mixed>>
             */
            public function fetchAllAssociative(string $sql, array $params = []): array
            {
                $this->log[] = ['kind' => 'select', 'sql' => $sql, 'params' => $params];
                if (str_contains($sql, 't.saved')) {
                    // The verify-colours listing: DBAL binds parameters as strings, so MySQL
                    // with emulated prepared statements rejects LIMIT 'N'. The stub refuses
                    // the bound form instead of silently serving rows.
                    if (\array_key_exists('lim', $params)) {
                        throw new \RuntimeException('LIMIT must be an inlined integer, not a bound :lim parameter');
                    }
                    if (!preg_match('/LIMIT\s+[0-9]+\z/', $sql)) {
                        throw new \RuntimeException('LIMIT must be an inlined non-negative integer');
                    }

                    return $this->verifyRows;
                }
                if (str_contains($sql, 'c.parent_id = UNHEX(:pid)') && isset($params['pid'])) {
                    // The line-calibration listing: the brothers keep the same own-product
                    // cover join as the variant cover query, in a stable id order, and the
                    // LIMIT stays an inlined integer (DBAL binds parameters as strings).
                    $flat = (string) preg_replace('/\s+/', ' ', $sql);
                    if (str_contains($flat, 'cover_id')) {
                        throw new \RuntimeException('product.cover_id does not exist in Shopware 6.7.12.1');
                    }
                    foreach (
                        [
                            'pm.id = c.product_media_id',
                            'pm.version_id = c.product_media_version_id',
                            'pm.product_id = c.id',
                            'pm.product_version_id = c.version_id',
                        ] as $clause
                    ) {
                        if (!str_contains($flat, $clause)) {
                            throw new \RuntimeException("the calibration join must keep its own-product clause: $clause");
                        }
                    }
                    if (!str_contains($flat, 'ORDER BY c.id')) {
                        throw new \RuntimeException('the calibration brother order must be stable (ORDER BY c.id)');
                    }
                    if (!preg_match('/LIMIT\s+[0-9]+\z/', $sql)) {
                        throw new \RuntimeException('the calibration LIMIT must be an inlined non-negative integer');
                    }

                    return $this->lineSiblingsByParent[strtolower((string) $params['pid'])] ?? [];
                }
                if (str_contains($sql, 'FROM product_translation pt') && isset($params['variant'])) {
                    $vid = strtolower((string) $params['variant']);
                    // Locking reads (FOR UPDATE) see the live state; plain reads inside
                    // an open transaction see its snapshot (a concurrent commit is
                    // invisible); outside a transaction the live state is served.
                    $source = str_contains($sql, 'FOR UPDATE') || $this->translationSnapshot === null
                        ? $this->translationsByVariant
                        : $this->translationSnapshot;

                    return $source[$vid]
                        ?? [['lang' => '2fbb5fe2e29a4d70aa5854ce7ce3e20b', 'shade_oklab' => '[0.62, 0.01, 0.03]']];
                }
                if (str_contains($sql, 'FROM product_option po') && isset($params['variant'])) {
                    return $this->optionHexByVariant[strtolower((string) $params['variant'])] ?? [];
                }
                if (str_contains($sql, 'hollywool_kit_recipe_role')) {
                    $recipeId = strtolower((string) ($params['recipe'] ?? ''));
                    if ($this->rolesQueryFailureFor !== null && $this->rolesQueryFailureFor === $recipeId) {
                        throw new \RuntimeException('boom');
                    }
                    $out = [];
                    foreach ($this->rolesByRecipe[$recipeId] ?? [] as $role) {
                        if (($role['kind'] ?? '') === 'yarn') {
                            $out[] = [
                                'id' => (string) $role['id'],
                                'role_key' => (string) $role['role_key'],
                                'quantity' => (int) ($role['quantity'] ?? 1),
                            ];
                        }
                    }

                    return $out;
                }
                if (str_contains($sql, 'FROM hollywool_kit_recipe')) {
                    $pattern = $params['pattern'] ?? null;
                    $out = [];
                    foreach ($this->recipes as $row) {
                        if ($pattern === null || (string) $row['pattern_key'] === (string) $pattern) {
                            $out[] = $row;
                        }
                    }

                    return $out;
                }

                return [];
            }

            /**
             * @param array<string, mixed> $params
             * @return array<string, mixed>|false
             */
            public function fetchAssociative(string $sql, array $params = []): array|false
            {
                $this->log[] = ['kind' => 'select', 'sql' => $sql, 'params' => $params];
                if (str_contains($sql, 'FROM product p') && str_contains($sql, 'product_media') && isset($params['variant'])) {
                    // Shopware 6.7 has no product.cover_id; the cover joins through the
                    // product's own product_media row. The stub refuses the dead column and
                    // a join that could pick another product's media. Review round 3: the
                    // cover is also re-read under the write lock, so the query runs with
                    // FOR UPDATE there - a locking read serves the live cover, a plain read
                    // inside an open transaction serves its snapshot (the same model as
                    // the translations: only a blocking re-read can see a concurrent swap).
                    $flat = (string) preg_replace('/\s+/', ' ', $sql);
                    if (str_contains($flat, 'cover_id')) {
                        throw new \RuntimeException('product.cover_id does not exist in Shopware 6.7.12.1');
                    }
                    foreach (
                        [
                            'pm.id = p.product_media_id',
                            'pm.version_id = p.product_media_version_id',
                            'pm.product_id = p.id',
                            'pm.product_version_id = p.version_id',
                        ] as $clause
                    ) {
                        if (!str_contains($flat, $clause)) {
                            throw new \RuntimeException("the cover join must keep its own-product clause: $clause");
                        }
                    }
                    $vid = strtolower((string) $params['variant']);
                    // Review round 4: the cover row carries the photo's fingerprint —
                    // path, uploaded_at, updated_at, file_size. A query that forgets a
                    // fingerprint column fails loudly (the path alone is not the
                    // photo's identity). A string cover value is a plain path with the
                    // default fingerprint; an array overrides any subset (a media
                    // replace at the same path bumps its timestamps through
                    // beforeTransaction, like a path swap in round 3).
                    foreach (['m.path', 'm.uploaded_at', 'm.updated_at', 'm.file_size'] as $col) {
                        if (!str_contains($flat, $col)) {
                            throw new \RuntimeException("the cover fingerprint must select $col");
                        }
                    }
                    $source = str_contains($sql, 'FOR UPDATE') || $this->coverSnapshot === null
                        ? $this->coverByVariant
                        : $this->coverSnapshot;
                    if (!\array_key_exists($vid, $source)) {
                        return false;
                    }
                    $cover = $source[$vid];
                    $meta = \is_array($cover) ? $cover : [];

                    return [
                        'media_path' => \is_array($cover) ? (string) ($cover['path'] ?? '') : (string) $cover,
                        'media_uploaded_at' => (string) ($meta['uploaded_at'] ?? '2026-12-01 10:00:00.000'),
                        'media_updated_at' => (string) ($meta['updated_at'] ?? '2026-12-01 10:00:00.000'),
                        'media_file_size' => (string) ($meta['file_size'] ?? '10240'),
                    ];
                }
                if (str_contains($sql, 'FOR UPDATE')) {
                    $recipeId = strtolower((string) ($params['id'] ?? ''));

                    return $this->recipesForUpdate[$recipeId] ?? false;
                }
                if (str_contains($sql, 'FROM product p') && isset($params['pid'])) {
                    $pid = strtolower((string) $params['pid']);

                    return $this->productsById[$pid] ?? false;
                }

                return false;
            }

            /**
             * @param array<string, mixed> $params
             * @return list<mixed>
             */
            public function fetchFirstColumn(string $sql, array $params = []): array
            {
                $this->log[] = ['kind' => 'select', 'sql' => $sql, 'params' => $params];
                if (str_contains($sql, 'parent_id = UNHEX(:pid)') && isset($params['pid'])) {
                    $pid = strtolower((string) $params['pid']);
                    if (isset($this->childrenRowsByParent[$pid])) {
                        $parentActive = (int) ($this->productsById[$pid]['active'] ?? 0);
                        $out = [];
                        foreach ($this->childrenRowsByParent[$pid] as $child) {
                            $eff = $child['active'] !== null ? (int) $child['active'] : $parentActive;
                            if ($eff === 1) {
                                $out[] = (string) $child['id'];
                            }
                        }

                        return $out;
                    }

                    return [];
                }
                if (str_contains($sql, 'hollywool_kit_recipe_role_option')) {
                    $roleId = strtolower((string) ($params['role'] ?? ''));

                    return $this->optionsByRole[$roleId] ?? [];
                }

                return [];
            }

            /**
             * @param array<string, mixed> $params
             */
            public function fetchOne(string $sql, array $params = []): mixed
            {
                $this->log[] = ['kind' => 'select', 'sql' => $sql, 'params' => $params];
                if (str_contains($sql, 'FROM product_translation') && isset($params['id'])) {
                    // The pattern product's custom fields. Review rework of #2423: the
                    // fresh read inside the append transaction is a locking one (FOR
                    // UPDATE), and the stub models InnoDB consistent reads for it like
                    // for the translations and covers - a plain SELECT inside an open
                    // transaction serves the pre-transaction snapshot (a concurrent
                    // draft save is invisible), a locking read serves the latest
                    // committed state. The branch sits first: the product-row-lock
                    // branch below would otherwise match "FROM product_translation"
                    // ("FROM product" + FOR UPDATE) and answer with a lock stub.
                    $pid = strtolower((string) $params['id']);
                    $source = str_contains($sql, 'FOR UPDATE') || $this->customFieldsSnapshot === null
                        ? $this->customFieldsByProduct
                        : $this->customFieldsSnapshot;

                    return $source[$pid] ?? false;
                }
                if (str_contains($sql, 'FROM product') && str_contains($sql, 'FOR UPDATE') && isset($params['id'])) {
                    $vid = strtolower((string) $params['id']);
                    $this->productLocks[] = $vid;

                    return \in_array($vid, $this->productsMissingForUpdate, true) ? null : 1;
                }
                if (str_contains($sql, 'COALESCE(p.active, 0)') && isset($params['pattern'])) {
                    return $this->patternActive ? 1 : 0;
                }
                if (str_contains($sql, 'COALESCE(p.child_count, 0)') && isset($params['pid'])) {
                    $pid = strtolower((string) $params['pid']);

                    return $this->productsById[$pid]['child_count'] ?? 0;
                }
                if (str_contains($sql, 'c.parent_id = UNHEX(:parent)') && isset($params['role'], $params['parent'])) {
                    // The source guard (PR #2423): is the parent already represented
                    // among the saved options by one of its children - any child,
                    // active or not (an inactive child still proves the saved options
                    // came from this parent)?
                    $roleId = strtolower((string) $params['role']);
                    $parentId = strtolower((string) $params['parent']);
                    $childIds = array_map(
                        static fn (array $child): string => strtolower((string) $child['id']),
                        $this->childrenRowsByParent[$parentId] ?? [],
                    );
                    foreach ($this->optionsByRole[$roleId] ?? [] as $optionPid) {
                        if (\in_array(strtolower((string) $optionPid), $childIds, true)) {
                            return 1;
                        }
                    }

                    return null;
                }

                return false;
            }

            /** @param array<string, mixed> $params */
            public function executeStatement(string $sql, array $params = []): int
            {
                $this->log[] = ['kind' => 'stmt', 'sql' => $sql, 'params' => $params];
                $this->statements[] = ['sql' => $sql, 'params' => $params];
                if (str_contains($sql, 'INSERT INTO hollywool_kit_recipe_role_option')) {
                    $roleId = (string) ($params['role'] ?? '');
                    $product = (string) ($params['product'] ?? '');
                    if ($roleId !== '' && $product !== '') {
                        $this->optionsByRole[$roleId][] = $product;
                    }

                    return 1;
                }
                if (str_contains($sql, 'UPDATE hollywool_kit_recipe SET revision')) {
                    $recipeId = (string) ($params['id'] ?? '');
                    $this->revisionByRecipe[$recipeId] = ($this->revisionByRecipe[$recipeId] ?? 0) + 1;

                    return 1;
                }

                return 1;
            }
        }
    }
}

namespace Psr\Log {
    if (!interface_exists(LoggerInterface::class)) {
        interface LoggerInterface
        {
            public function warning(string $message, array $context = []): void;
        }
    }
}

namespace Psr\Cache {
    if (!interface_exists(CacheItemInterface::class)) {
        interface CacheItemInterface
        {
            public function getKey(): string;

            public function get(): mixed;

            public function isHit(): bool;

            public function set(mixed $value): static;

            public function expiresAt(?\DateTimeInterface $expiration): static;

            public function expiresAfter(\DateInterval|int|null $time): static;
        }
    }
    if (!interface_exists(CacheItemPoolInterface::class)) {
        interface CacheItemPoolInterface
        {
            public function getItem(string $key): CacheItemInterface;

            /** @param list<string> $keys
             * @return iterable<string, CacheItemInterface> */
            public function getItems(array $keys = []): iterable;

            public function hasItem(string $key): bool;

            public function clear(): bool;

            public function deleteItem(string $key): bool;

            /** @param list<string> $keys */
            public function deleteItems(array $keys): bool;

            public function save(CacheItemInterface $item): bool;

            public function saveDeferred(CacheItemInterface $item): bool;

            public function commit(): bool;
        }
    }

    /** The pool the refresher gets as cache.object: key => reason, in memory. */
    final class ArrayCachePool implements CacheItemPoolInterface
    {
        /** @var array<string, mixed> the pool's state: saved keys only */
        public array $storage = [];
        /** @var list<string> keys asked for, in order */
        public array $requested = [];

        public function getItem(string $key): CacheItemInterface
        {
            $this->requested[] = $key;
            $item = new ArrayCacheItem($key);
            if (\array_key_exists($key, $this->storage)) {
                $item->set($this->storage[$key]);
                $item->markHit();
            }

            return $item;
        }

        public function getItems(array $keys = []): iterable
        {
            $out = [];
            foreach ($keys as $key) {
                $out[$key] = $this->getItem($key);
            }

            return $out;
        }

        public function hasItem(string $key): bool
        {
            return \array_key_exists($key, $this->storage);
        }

        public function clear(): bool
        {
            $this->storage = [];

            return true;
        }

        public function deleteItem(string $key): bool
        {
            unset($this->storage[$key]);

            return true;
        }

        public function deleteItems(array $keys): bool
        {
            foreach ($keys as $key) {
                unset($this->storage[$key]);
            }

            return true;
        }

        public function save(CacheItemInterface $item): bool
        {
            $this->storage[$item->getKey()] = $item->get();

            return true;
        }

        public function saveDeferred(CacheItemInterface $item): bool
        {
            return $this->save($item);
        }

        public function commit(): bool
        {
            return true;
        }
    }

    final class ArrayCacheItem implements CacheItemInterface
    {
        private mixed $value = null;
        private bool $hit = false;

        public function __construct(private readonly string $key)
        {
        }

        public function getKey(): string
        {
            return $this->key;
        }

        public function get(): mixed
        {
            return $this->value;
        }

        public function isHit(): bool
        {
            return $this->hit;
        }

        public function set(mixed $value): static
        {
            $this->value = $value;

            return $this;
        }

        public function expiresAt(?\DateTimeInterface $expiration): static
        {
            return $this;
        }

        public function expiresAfter(\DateInterval|int|null $time): static
        {
            return $this;
        }

        public function markHit(): void
        {
            $this->hit = true;
        }
    }
}

namespace Shopware\Core {
    if (!class_exists(Defaults::class)) {
        final class Defaults
        {
            public const LANGUAGE_SYSTEM = '2fbb5fe2e29a4d70aa5854ce7ce3e20b';
            public const LIVE_VERSION = '0fa91ce3e96a4bc2be4bd9ce752c3425';
        }
    }
}

namespace Shopware\Core\Framework\MessageQueue\ScheduledTask {
    if (!class_exists(ScheduledTaskHandler::class)) {
        // Stub of the scheduled-task parent so the refresh task handler (which runs
        // the refresher with apply=true in the background) can be exercised too.
        abstract class ScheduledTaskHandler
        {
            public function __construct(
                public \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository $scheduledTaskRepository,
                public \Psr\Log\LoggerInterface $exceptionLogger,
            ) {
            }

            public function run(): void
            {
            }
        }
    }
}

namespace Shopware\Core\Framework {
    if (!class_exists(Context::class)) {
        final class Context
        {
            public static function createDefaultContext(): self
            {
                return new self();
            }
        }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer {
    if (!class_exists(EntityRepository::class)) {
        class EntityRepository
        {
            /** @var list<array{id: string, customFields: array<string, mixed>}> recorded DAL updates */
            public array $updates = [];
            /** @var (callable(array<string, mixed>): void)|null applied per update: simulates the write landing in the database */
            public $onUpdate = null;

            /**
             * The DAL id contract: 32 lowercase hex chars, as the SQL layer reads them
             * (LOWER(HEX(id))). A binary id is the serializer's failure mode - the stub
             * fails loudly instead of silently recording it.
             *
             * @param list<array<string, mixed>> $data
             * @return list<mixed>
             */
            public function update(array $data, \Shopware\Core\Framework\Context $context): array
            {
                foreach ($data as $payload) {
                    $id = (string) $payload['id'];
                    if (!preg_match('/^[0-9a-f]{32}\z/', $id)) {
                        throw new \RuntimeException(
                            'DAL id must be 32 lowercase hex chars, got ' . strlen($id) . ' bytes: ' . bin2hex($id),
                        );
                    }
                    $this->updates[] = [
                        'id' => $id,
                        'customFields' => $payload['customFields'] ?? [],
                    ];
                    if ($this->onUpdate !== null) {
                        ($this->onUpdate)($payload);
                    }
                }

                return [];
            }
        }
    }
}

namespace Shopware\Core\Framework\Uuid {
    if (!class_exists(Uuid::class)) {
        final class Uuid
        {
            private static int $seq = 0;

            public static function randomHex(): string
            {
                return str_pad(dechex(++self::$seq), 32, '0', STR_PAD_LEFT);
            }

            public static function fromHexToBytes(string $hex): string
            {
                return pack('H*', $hex);
            }
        }
    }
}

namespace Hollywool\KnittingKits\Kit {
    if (!class_exists(ShadeImageLoader::class)) {
        // Stub of the GD loader: serves fixture RGB buffers by media path. The optional
        // 4th tuple element is the opacity mask (null when the fixture has none); the
        // 'sha256' key carries the content hash of the fixture the stub currently holds
        // at the path (round 5: the write path re-verifies it under the lock through
        // contentHash(), so a bytes swap at the same path is a different photo).
        final class ShadeImageLoader
        {
            /** @var array<string, array{0: int, 1: int, 2: string, 3?: ?string}|null> media path => [w, h, rgb, ?valid] or null */
            public array $byPath = [];
            /** @var list<string> media paths asked for, in order */
            public array $loaded = [];
            /** @var list<string> media paths hashed by contentHash, in order */
            public array $hashed = [];

            /** @return array{0: int, 1: int, 2: string, 3: ?string, sha256: string}|null */
            public function loadByMediaPath(string $mediaPath): ?array
            {
                $this->loaded[] = $mediaPath;
                $row = $this->byPath[$mediaPath] ?? null;
                if ($row === null) {
                    return null;
                }

                return [$row[0], $row[1], $row[2], $row[3] ?? null, 'sha256' => (string) $this->hashOf($mediaPath)];
            }

            /** Review round 5: the content hash of the fixture bytes at the path, null when the stub serves none. */
            public function contentHash(string $mediaPath): ?string
            {
                $this->hashed[] = $mediaPath;

                return $this->hashOf($mediaPath);
            }

            /** The fixture row at the path IS the file's content in stub-land, so the hash follows it. */
            private function hashOf(string $mediaPath): ?string
            {
                $row = $this->byPath[$mediaPath] ?? null;

                return $row === null ? null : sha1(serialize([$row[0], $row[1], $row[2], $row[3] ?? null]));
            }
        }
    }
}

namespace {
    use Doctrine\DBAL\Connection;
    use Hollywool\KnittingKits\Kit\DraftReadiness;
    use Hollywool\KnittingKits\Kit\KitCustomFieldRecipeMapper;
    use Hollywool\KnittingKits\Kit\KitOptionVariantExpander;
    use Hollywool\KnittingKits\Kit\KitShadeRefresher;
    use Hollywool\KnittingKits\Kit\ShadeColourMeter;
    use Hollywool\KnittingKits\Kit\ShadeImageLoader;
    use Psr\Cache\ArrayCachePool;
    use Psr\Log\LoggerInterface;
    use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;

    final class RecordingLogger implements LoggerInterface
    {
        /** @var list<string> */
        public array $warnings = [];
        /** @var list<array{message: string, context: array<string, mixed>}> messages with their context (asserted by the source-guard tests) */
        public array $records = [];

        public function warning(string $message, array $context = []): void
        {
            $this->warnings[] = $message;
            $this->records[] = ['message' => $message, 'context' => $context];
        }
    }

    $root = dirname(__DIR__, 3);
    require_once $root . '/src/Kit/DraftReadiness.php';
    require_once $root . '/src/Kit/KitCustomFieldSchema.php';
    require_once $root . '/src/Kit/DraftRecipeKey.php';
    require_once $root . '/src/Kit/KitCustomFieldRecipeMapper.php';
    require_once $root . '/src/Kit/KitOptionVariantExpander.php';
    require_once $root . '/src/Kit/KitPresentation.php';
    // The real meter, but one measurement per distinct photo: the sections measure the same
    // fixture photos dozens of times, and the pure-PHP meter overran the 60 s wrapper timeout
    // on cloud runners. The shipped source is loaded under another name; the class the
    // refresher receives only remembers its answers and keeps one real meter for all photos of
    // one refresher. measure() depends on its arguments alone
    // (ShadeColourMeterSelfTest drives the shipped class itself).
    $meterSource = (string) file_get_contents($root . '/src/Kit/ShadeColourMeter.php');
    $meterSource = str_replace('final class ShadeColourMeter' . "\n", 'final class ShadeColourMeterShipped' . "\n", $meterSource, $meterRenamed);
    if ($meterRenamed !== 1) {
        fwrite(STDERR, "ShadeColourMeter: class line not found, the memo harness must be updated\n");
        exit(2);
    }
    eval(substr($meterSource, \strlen('<?php')));
    eval(<<<'PHP'
        namespace Hollywool\KnittingKits\Kit;
        final class ShadeColourMeter
        {
            private array $measured = [];
            private ?ShadeColourMeterShipped $shipped = null;

            public function measure(int $width, int $height, string $rgb, ?string $valid = null): array
            {
                $key = hash('sha256', serialize([$width, $height, $rgb, $valid]));

                return $this->measured[$key] ??= ($this->shipped ??= new ShadeColourMeterShipped())->measure($width, $height, $rgb, $valid);
            }

            public static function __callStatic(string $name, array $args): mixed
            {
                return ShadeColourMeterShipped::$name(...$args);
            }
        }
        PHP);
    require_once $root . '/src/Kit/KitShadeRefresher.php';
    require_once $root . '/src/ScheduledTask/KitShadeRefreshTaskHandler.php';

    $failures = [];
    $check = static function (bool $cond, string $msg) use (&$failures): void {
        if (!$cond) {
            $failures[] = $msg;
            fwrite(STDERR, "FAIL: $msg\n");
        }
    };

    $patternProduct = str_repeat('a', 32);
    $yarnParent = str_repeat('b', 32);
    $shadeExisting = str_repeat('c', 32);
    $shadeNew = str_repeat('d', 32);
    $shadeDelisted = str_repeat('e', 32);
    $curatedLeaf = str_repeat('f', 32);
    $needleVariant = str_repeat('9', 32);
    $goodRecipeId = str_repeat('1', 32);
    $brokenRecipeId = str_repeat('2', 32);
    $mainRoleId = str_repeat('3', 32);
    $contrastRoleId = str_repeat('4', 32);
    $needleRoleId = str_repeat('5', 32);

    $downloadId = str_repeat('7', 32);
    $pdfSha = str_repeat('8', 64);
    $goodKey = 'draft-sweater-88888888-s';
    $customFields = [
        'hollywool_kit_enabled' => true,
        'hollywool_kit_extraction_status' => 'verified',
        'hollywool_kit_source_download_id' => $downloadId,
        'hollywool_kit_source_pdf_sha256' => $pdfSha,
        'hollywool_kit_source_languages' => 'en',
        'hollywool_kit_pattern_key' => 'sweater',
        'hollywool_kit_main_yarn_product_id' => $yarnParent,
        'hollywool_kit_needle_product_ids' => [$needleVariant],
        'hollywool_kit_sizes_json' => json_encode([
            [
                'size_key' => 's',
                'size_label' => 'S',
                'roles' => [
                    ['role_key' => 'main', 'kind' => 'yarn', 'quantity' => 2],
                    ['role_key' => 'contrast', 'kind' => 'yarn', 'quantity' => 1, 'option_product_ids' => [$curatedLeaf]],
                    ['role_key' => 'needles', 'kind' => 'needle', 'quantity' => 1, 'needle_mm' => 4.0],
                ],
            ],
        ]),
    ];

    /** Published recipe is the critical case: sync never touches it again. */
    $buildConn = static function () use (
        $patternProduct,
        $yarnParent,
        $shadeExisting,
        $shadeNew,
        $shadeDelisted,
        $curatedLeaf,
        $needleVariant,
        $goodRecipeId,
        $brokenRecipeId,
        $mainRoleId,
        $contrastRoleId,
        $needleRoleId,
        $customFields,
        $downloadId,
        $pdfSha,
        $goodKey,
    ): Connection {
        $conn = new Connection();
        $conn->recipes = [
            ['id' => $brokenRecipeId, 'recipe_key' => 'broken:s', 'pattern_key' => 'broken', 'pattern_product_id' => $patternProduct, 'size_key' => 's', 'active' => 0],
            ['id' => $goodRecipeId, 'recipe_key' => $goodKey, 'pattern_key' => 'sweater', 'pattern_product_id' => $patternProduct, 'size_key' => 's', 'active' => 1, 'source_download_id' => $downloadId, 'source_sha256' => $pdfSha],
        ];
        $conn->rolesQueryFailureFor = $brokenRecipeId;
        $conn->rolesByRecipe = [
            $goodRecipeId => [
                ['id' => $mainRoleId, 'role_key' => 'main', 'kind' => 'yarn', 'quantity' => 2],
                ['id' => $contrastRoleId, 'role_key' => 'contrast', 'kind' => 'yarn', 'quantity' => 1],
                ['id' => $needleRoleId, 'role_key' => 'needles', 'kind' => 'needle', 'quantity' => 1],
            ],
        ];
        $conn->customFieldsByProduct = [$patternProduct => (string) json_encode($customFields)];
        $conn->productsById = [
            $yarnParent => ['id' => $yarnParent, 'active' => 1, 'child_count' => 3, 'parent_active' => null],
            $curatedLeaf => ['id' => $curatedLeaf, 'active' => 1, 'child_count' => 0, 'parent_active' => null],
            $needleVariant => ['id' => $needleVariant, 'active' => 1, 'child_count' => 0, 'parent_active' => null],
        ];
        $conn->childrenRowsByParent = [
            $yarnParent => [
                ['id' => $shadeExisting, 'active' => 1],
                ['id' => $shadeNew, 'active' => 1],
                ['id' => $shadeDelisted, 'active' => 0],
            ],
        ];
        $conn->optionsByRole = [
            $mainRoleId => [$shadeExisting],
            $needleRoleId => [$needleVariant],
        ];
        $conn->recipesForUpdate = [$goodRecipeId => ['id' => $goodRecipeId]];

        return $conn;
    };

    $makeService = static fn (Connection $conn, ?LoggerInterface $logger = null, ?ShadeImageLoader $loader = null, ?EntityRepository $repo = null, ?\Psr\Cache\CacheItemPoolInterface $cache = null): KitShadeRefresher =>
        new KitShadeRefresher(
            $conn,
            new KitCustomFieldRecipeMapper(new DraftReadiness()),
            new KitOptionVariantExpander(),
            new ShadeColourMeter(),
            $loader ?? new ShadeImageLoader(),
            $repo ?? new EntityRepository(),
            $cache,
            $logger,
        );

    // CI runs the three section groups in separate processes (--group=a|b|c): the whole
    // file in one process measures fixture photos for ~35 s and once overran the
    // wrapper's 60 s timeout on a loaded runner. Without --group all groups run here.
    $group = 'all';
    foreach (\array_slice($argv, 1) as $groupArg) {
        if (\preg_match('/\A--group=(?<g>[a-z]++)\z/', (string) $groupArg, $groupMatch)) {
            $group = $groupMatch['g'];
        }
    }
    if (!\in_array($group, ['all', 'a', 'b', 'c'], true)) {
        fwrite(STDERR, "unknown --group=$group (expected a, b or c)\n");
        exit(2);
    }

    // The system language id, shared by every group's fixtures (section 5 defined it originally).
    $sys = '2fbb5fe2e29a4d70aa5854ce7ce3e20b';

    // Shared fixture photos and line builders for every group.
    $fixtureDir = __DIR__ . '/fixtures/shade-meter';
    $goodRgb = (string) file_get_contents($fixtureDir . '/chroma_high.rgb');
    $reviewRgb = (string) file_get_contents($fixtureDir . '/chroma_medium.rgb');
    $goodFixture = json_decode((string) file_get_contents($fixtureDir . '/chroma_high.json'), true);
    $expectedOklab = array_map(static fn ($v): float => round((float) $v, 4) + 0.0, $goodFixture['oklab']);

    // Calibration brother rows of one line: every brother's own cover is the good photo
    // (a fresh measurement returns $expectedOklab) and its stored colour is shifted by
    // offsets[$i]/100 in L, so the distance of brother $i is exactly offsets[$i]
    // (d = 100*|delta L|).
    $lineSiblings = static function (string $parent, array $offsets) use ($expectedOklab): array {
        $rows = [];
        foreach ($offsets as $i => $offset) {
            $rows[] = [
                'id' => bin2hex(pack('n', $i) . str_repeat("\xe1", 14)),
                'saved' => (string) json_encode([$expectedOklab[0] + $offset / 100.0, $expectedOklab[1], $expectedOklab[2]]),
                'media_path' => 'media/aa/sib-' . sprintf('%02d', $i) . '.jpg',
            ];
        }

        return [$parent => $rows];
    };
    $loadSiblings = static function (ShadeImageLoader $loader, array $siblings) use ($goodRgb): void {
        foreach ($siblings as $rows) {
            foreach ($rows as $row) {
                $loader->byPath[$row['media_path']] = [200, 200, $goodRgb];
            }
        }
    };
    // The good line of the base fixture: three brothers sitting exactly on their stored colours.
    $siblingsOk = $lineSiblings($yarnParent, [0.0, 0.0, 0.0]);

    // Synthetic 200x200 label scenes for label-gate tests in Group A.
    $makeLabelScene = static function (string $mode): string {
        $w = 200;
        $h = 200;
        $buf = str_repeat("\xff\xff\xff", $w * $h);
        $set = static function (int $x, int $y, int $r, int $g, int $b) use (&$buf, $w): void {
            $off = 3 * ($y * $w + $x);
            $buf[$off] = \chr($r);
            $buf[$off + 1] = \chr($g);
            $buf[$off + 2] = \chr($b);
        };
        $baseLin = [];
        foreach ([150, 120, 210] as $c) {
            $u = $c / 255.0;
            $baseLin[] = $u <= 0.04045 ? $u / 12.92 : (($u + 0.055) / 1.055) ** 2.4;
        }
        for ($y = 20; $y < 180; ++$y) {
            for ($x = 20; $x < 180; ++$x) {
                $s = 0.25 + 0.75 * (($x - 20) / 159.0);
                $rgbPx = [];
                foreach ($baseLin as $c) {
                    $v = $c * $s;
                    $sr = $v <= 0.0031308 ? 12.92 * $v : 1.055 * ($v ** (1.0 / 2.4)) - 0.055;
                    $rgbPx[] = max(0, min(255, (int) round($sr * 255.0)));
                }
                $set($x, $y, $rgbPx[0], $rgbPx[1], $rgbPx[2]);
            }
        }
        for ($y = 132; $y < 180; ++$y) {
            for ($x = 20; $x < 180; ++$x) {
                $set($x, $y, 232, 232, 232);
            }
        }
        if ($mode === 'brown_label') {
            for ($y = 92; $y < 132; ++$y) {
                for ($x = 25; $x < 175; ++$x) {
                    $set($x, $y, 120, 82, 48);
                }
            }
        }

        return $buf;
    };

    if ($group === 'all' || $group === 'a') {
        require __DIR__ . '/KitShadeRefresherSelfTestGroupA.php';
    }
    if ($group === 'all' || $group === 'b') {
        require __DIR__ . '/KitShadeRefresherSelfTestGroupB.php';
    }
    if ($group === 'all' || $group === 'c') {
        require __DIR__ . '/KitShadeRefresherSelfTestGroupC.php';
    }

    if ($failures !== []) {
        exit(1);
    }
    echo "OK\n";
}
