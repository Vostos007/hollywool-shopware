<?php declare(strict_types=1);

namespace Hollywool\Projects\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Every write that belongs to one author takes the customer id and filters on it, so a
 * foreign project id changes nothing. Ids go in and out as lowercase hex.
 */
class ProjectStore
{
    public const PAGE_SIZE = 12;
    public const COMMENTS_PER_HOUR = 10;

    public function __construct(private readonly Connection $db)
    {
    }

    private static function now(): string
    {
        return (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }

    private function nullableBin(?string $hex): ?string
    {
        return $hex !== null && Uuid::isValid($hex) ? Uuid::fromHexToBytes($hex) : null;
    }

    /** @param array<string,mixed> $row */
    private function hexRow(array $row, array $idColumns): array
    {
        foreach ($idColumns as $column) {
            if (isset($row[$column]) && $row[$column] !== null) {
                $row[$column] = Uuid::fromBytesToHex($row[$column]);
            }
        }

        return $row;
    }

    /**
     * Needs the aliases p (product), pp (its parent) and the parameter :s (sales channel). As in
     * Shopware, a variant inherits the parent's visibility only when it has no visibility rows of
     * its own; with its own rows (even for other channels) the parent's are not looked at.
     */
    private const VISIBLE_IN_CHANNEL = 'COALESCE(p.`active`, pp.`active`) = 1 AND EXISTS (
        SELECT 1 FROM `product_visibility` v WHERE v.`product_version_id` = p.`version_id`
        AND v.`sales_channel_id` = :s AND v.`visibility` >= 10
        AND v.`product_id` = CASE WHEN p.`parent_id` IS NOT NULL AND NOT EXISTS (
            SELECT 1 FROM `product_visibility` o WHERE o.`product_id` = p.`id` AND o.`product_version_id` = p.`version_id`
        ) THEN p.`parent_id` ELSE p.`id` END)';

    private const PROJECT_IDS = ['id', 'customer_id', 'sales_channel_id', 'language_id', 'pattern_product_id', 'published_pattern_id'];

    // --- author ---------------------------------------------------------------------------

    public function pseudonym(string $customerId): ?string
    {
        $value = $this->db->fetchOne('SELECT `pseudonym` FROM `hollywool_project_author` WHERE `customer_id` = :c', ['c' => Uuid::fromHexToBytes($customerId)]);

        return $value === false ? null : (string) $value;
    }

    public function savePseudonym(string $customerId, string $pseudonym): void
    {
        $this->db->executeStatement(
            'INSERT INTO `hollywool_project_author` (`customer_id`, `pseudonym`, `created_at`) VALUES (:c, :p, :n)
             ON DUPLICATE KEY UPDATE `pseudonym` = VALUES(`pseudonym`), `updated_at` = VALUES(`created_at`)',
            ['c' => Uuid::fromHexToBytes($customerId), 'p' => $pseudonym, 'n' => self::now()],
        );
    }

    // --- own projects ---------------------------------------------------------------------

    public function create(string $customerId, string $salesChannelId, string $languageId, string $title, ?string $patternProductId): string
    {
        $id = Uuid::randomHex();
        $this->db->insert('hollywool_project', [
            'id' => Uuid::fromHexToBytes($id),
            'customer_id' => Uuid::fromHexToBytes($customerId),
            'sales_channel_id' => Uuid::fromHexToBytes($salesChannelId),
            'language_id' => Uuid::fromHexToBytes($languageId),
            'title' => $title,
            // A hidden or inactive product is not a pattern the work can point to: NULL, not a dead link.
            'pattern_product_id' => $this->nullableBin($this->visibleProductId($patternProductId, $salesChannelId)),
            'created_at' => self::now(),
        ]);

        return $id;
    }

    /**
     * The id back when the product is active and shown in this sales channel (a variant takes
     * both from its parent when it has no value of its own), else null.
     */
    public function visibleProductId(?string $productId, string $salesChannelId): ?string
    {
        if ($productId === null || !Uuid::isValid($productId)) {
            return null;
        }
        $found = $this->db->fetchOne(
            'SELECT 1 FROM `product` p LEFT JOIN `product` pp ON pp.`id` = p.`parent_id` AND pp.`version_id` = p.`version_id`
             WHERE p.`id` = :i AND p.`version_id` = :v AND ' . self::VISIBLE_IN_CHANNEL . ' LIMIT 1',
            ['i' => Uuid::fromHexToBytes($productId), 'v' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION), 's' => Uuid::fromHexToBytes($salesChannelId)],
        );

        return $found === false || $found === null ? null : $productId;
    }

    public function findOwned(string $projectId, string $customerId): ?array
    {
        if (!Uuid::isValid($projectId)) {
            return null;
        }
        $row = $this->db->fetchAssociative(
            'SELECT * FROM `hollywool_project` WHERE `id` = :i AND `customer_id` = :c',
            ['i' => Uuid::fromHexToBytes($projectId), 'c' => Uuid::fromHexToBytes($customerId)],
        );

        return $row === false ? null : $this->hexRow($row, self::PROJECT_IDS);
    }

    /** @return list<array<string,mixed>> */
    public function listOwned(string $customerId, string $salesChannelId): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT p.*, (SELECT COUNT(*) FROM `hollywool_project_update` u WHERE u.`project_id` = p.`id`) AS update_count,
                    (SELECT ph.`id` FROM `hollywool_project_photo` ph WHERE ph.`project_id` = p.`id` ORDER BY ph.`created_at` ASC LIMIT 1) AS cover_photo_id
             FROM `hollywool_project` p WHERE p.`customer_id` = :c AND p.`sales_channel_id` = :s
             ORDER BY COALESCE(p.`updated_at`, p.`created_at`) DESC, p.`id`',
            ['c' => Uuid::fromHexToBytes($customerId), 's' => Uuid::fromHexToBytes($salesChannelId)],
        );

        return array_map(fn (array $row) => $this->hexRow($row, [...self::PROJECT_IDS, 'cover_photo_id']), $rows);
    }

    public function touch(string $projectId): void
    {
        $this->db->executeStatement('UPDATE `hollywool_project` SET `updated_at` = :n WHERE `id` = :i', ['n' => self::now(), 'i' => Uuid::fromHexToBytes($projectId)]);
    }

    public function rename(string $projectId, string $customerId, string $title): void
    {
        $this->db->executeStatement(
            'UPDATE `hollywool_project` SET `title` = :t, `updated_at` = :n WHERE `id` = :i AND `customer_id` = :c',
            ['t' => $title, 'n' => self::now(), 'i' => Uuid::fromHexToBytes($projectId), 'c' => Uuid::fromHexToBytes($customerId)],
        );
    }

    public function setProgress(string $projectId, string $customerId, string $state): void
    {
        // The stage never publishes anything and never touches the notes (V55).
        $this->db->executeStatement(
            'UPDATE `hollywool_project` SET `progress_state` = :s, `updated_at` = :n WHERE `id` = :i AND `customer_id` = :c',
            ['s' => $state, 'n' => self::now(), 'i' => Uuid::fromHexToBytes($projectId), 'c' => Uuid::fromHexToBytes($customerId)],
        );
    }

    public function delete(string $projectId, string $customerId): ?array
    {
        $project = $this->findOwned($projectId, $customerId);
        if ($project === null) {
            return null;
        }
        $files = $this->photoFiles($projectId);
        $this->db->executeStatement('DELETE FROM `hollywool_project` WHERE `id` = :i AND `customer_id` = :c', ['i' => Uuid::fromHexToBytes($projectId), 'c' => Uuid::fromHexToBytes($customerId)]);

        return $files;
    }

    /** @return list<string> */
    private function photoFiles(string $projectId): array
    {
        return array_map('strval', $this->db->fetchFirstColumn('SELECT `file_name` FROM `hollywool_project_photo` WHERE `project_id` = :i', ['i' => Uuid::fromHexToBytes($projectId)]));
    }

    // --- diary, photos, materials -----------------------------------------------------------

    public function addUpdate(string $projectId, ?string $stage, string $body, bool $isPublic): string
    {
        $id = Uuid::randomHex();
        $this->db->insert('hollywool_project_update', [
            'id' => Uuid::fromHexToBytes($id),
            'project_id' => Uuid::fromHexToBytes($projectId),
            'stage' => $stage,
            'body' => $body,
            'is_public' => $isPublic ? 1 : 0,
            'created_at' => self::now(),
        ]);
        $this->touch($projectId);

        return $id;
    }

    /** Newest first (V55). @return list<array<string,mixed>> */
    public function updates(string $projectId): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT * FROM `hollywool_project_update` WHERE `project_id` = :i ORDER BY `created_at` DESC, `id` DESC',
            ['i' => Uuid::fromHexToBytes($projectId)],
        );

        return array_map(fn (array $r) => $this->hexRow($r, ['id', 'project_id']), $rows);
    }

    public function setUpdatePublic(string $projectId, string $updateId, bool $isPublic): void
    {
        $bin = Uuid::fromHexToBytes($projectId);
        // The flag and the cut of both revisions are one step under the lock of the project row: a
        // moderator's approval can run before or after it, never in between.
        $this->db->transactional(function () use ($bin, $projectId, $updateId, $isPublic): void {
            $row = $this->lockRevisions($bin);
            $this->db->executeStatement(
                'UPDATE `hollywool_project_update` SET `is_public` = :p WHERE `id` = :u AND `project_id` = :i',
                ['p' => $isPublic ? 1 : 0, 'u' => Uuid::fromHexToBytes($updateId), 'i' => $bin],
            );
            if (!$isPublic && $row !== false) {
                // The entry and the photos that hang on it leave both copies: a guest reads nothing else.
                $this->cutRevisions($projectId, $bin, $row, [$updateId], []);
            }
            $this->touch($projectId);
        });
    }

    public function addPhoto(string $projectId, ?string $updateId, string $fileName, int $width, int $height, string $alt, bool $isPublic): string
    {
        $id = Uuid::randomHex();
        $this->db->insert('hollywool_project_photo', [
            'id' => Uuid::fromHexToBytes($id),
            'project_id' => Uuid::fromHexToBytes($projectId),
            'update_id' => $this->nullableBin($updateId),
            'file_name' => $fileName,
            'width' => $width,
            'height' => $height,
            'alt' => $alt === '' ? null : $alt,
            'is_public' => $isPublic ? 1 : 0,
            'created_at' => self::now(),
        ]);
        $this->touch($projectId);

        return $id;
    }

    /** @return list<array<string,mixed>> */
    public function photos(string $projectId): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT * FROM `hollywool_project_photo` WHERE `project_id` = :i ORDER BY `created_at` ASC, `id`',
            ['i' => Uuid::fromHexToBytes($projectId)],
        );

        return array_map(fn (array $r) => $this->hexRow($r, ['id', 'project_id', 'update_id']), $rows);
    }

    public function setPhotoPublic(string $projectId, string $photoId, bool $isPublic): void
    {
        $bin = Uuid::fromHexToBytes($projectId);
        $this->db->transactional(function () use ($bin, $projectId, $photoId, $isPublic): void {
            $row = $this->lockRevisions($bin);
            $this->db->executeStatement(
                'UPDATE `hollywool_project_photo` SET `is_public` = :p WHERE `id` = :u AND `project_id` = :i',
                ['p' => $isPublic ? 1 : 0, 'u' => Uuid::fromHexToBytes($photoId), 'i' => $bin],
            );
            if (!$isPublic && $row !== false) {
                $this->cutRevisions($projectId, $bin, $row, [], [$photoId]);
            }
            $this->touch($projectId);
        });
    }

    /**
     * Revoke, submit and approve each read a copy, change it and write it whole. They run one after
     * another under the lock of the project row, so a second revoke never starts from the copy the
     * first one has already cut and puts the removed text back. Call inside a transaction.
     *
     * @return array<string,mixed>|false
     */
    private function lockRevisions(string $bin): array|false
    {
        return $this->db->fetchAssociative('SELECT `published_revision`, `pending_revision`, `review_state` FROM `hollywool_project` WHERE `id` = :i FOR UPDATE', ['i' => $bin]);
    }

    /**
     * Cuts the revoked entries and photos out of the published copy and the copy waiting for
     * review. A published copy that no longer passes the admission rule (no photo left, nothing
     * to say) goes back to private whole; a pending copy in that state is dropped.
     *
     * @param array<string,mixed> $row
     * @param list<string>        $updateIds
     * @param list<string>        $photoIds
     */
    private function cutRevisions(string $projectId, string $bin, array $row, array $updateIds, array $photoIds): void
    {
        if (!empty($row['published_revision'])) {
            $snapshot = json_decode((string) $row['published_revision'], true) ?: [];
            $clean = ProjectSnapshot::withoutPrivate($snapshot, $updateIds, $photoIds);
            if ($clean !== $snapshot) {
                if (ProjectSnapshot::readiness($clean) !== null) {
                    $this->unpublish($projectId, 'none', null);

                    return;
                }
                $this->db->executeStatement(
                    'UPDATE `hollywool_project` SET `published_revision` = :r, `published_score` = :sc, `updated_at` = :n WHERE `id` = :i',
                    ['r' => json_encode($clean, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), 'sc' => ProjectSnapshot::score($clean), 'n' => self::now(), 'i' => $bin],
                );
            }
        }
        if (!empty($row['pending_revision'])) {
            $snapshot = json_decode((string) $row['pending_revision'], true) ?: [];
            $clean = ProjectSnapshot::withoutPrivate($snapshot, $updateIds, $photoIds);
            if ($clean !== $snapshot) {
                if (ProjectSnapshot::readiness($clean) !== null) {
                    $this->db->executeStatement(
                        'UPDATE `hollywool_project` SET `pending_revision` = NULL, `review_state` = \'none\', `updated_at` = :n WHERE `id` = :i AND `review_state` = \'pending\'',
                        ['n' => self::now(), 'i' => $bin],
                    );
                } else {
                    $this->db->executeStatement(
                        'UPDATE `hollywool_project` SET `pending_revision` = :r, `updated_at` = :n WHERE `id` = :i',
                        ['r' => json_encode($clean, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), 'n' => self::now(), 'i' => $bin],
                    );
                }
            }
        }
    }

    public function addMaterial(string $projectId, ?string $productId, ?string $label, ?int $quantity, ?string $unit): void
    {
        $this->db->insert('hollywool_project_material', [
            'id' => Uuid::fromHexToBytes(Uuid::randomHex()),
            'project_id' => Uuid::fromHexToBytes($projectId),
            'product_id' => $this->nullableBin($productId),
            'custom_label' => $label,
            'quantity' => $quantity,
            'unit' => $unit,
            'created_at' => self::now(),
        ]);
        $this->touch($projectId);
    }

    public function removeMaterial(string $projectId, string $materialId): void
    {
        $this->db->executeStatement(
            'DELETE FROM `hollywool_project_material` WHERE `id` = :m AND `project_id` = :i',
            ['m' => Uuid::fromHexToBytes($materialId), 'i' => Uuid::fromHexToBytes($projectId)],
        );
        $this->touch($projectId);
    }

    /** @return list<array<string,mixed>> */
    public function materials(string $projectId): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT * FROM `hollywool_project_material` WHERE `project_id` = :i ORDER BY `created_at` ASC, `id`',
            ['i' => Uuid::fromHexToBytes($projectId)],
        );

        return array_map(fn (array $r) => $this->hexRow($r, ['id', 'project_id', 'product_id']), $rows);
    }

    /**
     * Name and number of products for material rows: the variant name when it has one, else
     * its parent's (variants of yarn carry the colour only in the options).
     *
     * @param list<string> $productIds
     *
     * Only products that are active and shown in the given sales channel get a label: a hidden
     * product has no name and no link on a public page.
     *
     * @return array<string,array{name:string,number:string,parentId:?string}>
     */
    public function productLabels(array $productIds, string $languageId, string $salesChannelId): array
    {
        $ids = array_values(array_filter(array_unique($productIds), static fn ($i) => Uuid::isValid($i)));
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->fetchAllAssociative(
            'SELECT LOWER(HEX(p.`id`)) AS id, p.`product_number`, LOWER(HEX(p.`parent_id`)) AS parent_id,
                    COALESCE(t.`name`, pt.`name`) AS name
             FROM `product` p
             LEFT JOIN `product` pp ON pp.`id` = p.`parent_id` AND pp.`version_id` = p.`version_id`
             LEFT JOIN `product_translation` t ON t.`product_id` = p.`id` AND t.`product_version_id` = p.`version_id` AND t.`language_id` = :l
             LEFT JOIN `product_translation` pt ON pt.`product_id` = p.`parent_id` AND pt.`product_version_id` = p.`version_id` AND pt.`language_id` = :l
             WHERE p.`id` IN (:ids) AND p.`version_id` = :v AND ' . self::VISIBLE_IN_CHANNEL,
            ['l' => Uuid::fromHexToBytes($languageId), 's' => Uuid::fromHexToBytes($salesChannelId), 'ids' => array_map([Uuid::class, 'fromHexToBytes'], $ids), 'v' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
            ['ids' => ArrayParameterType::BINARY],
        );
        $out = [];
        foreach ($rows as $row) {
            $out[$row['id']] = ['name' => (string) ($row['name'] ?? ''), 'number' => (string) $row['product_number'], 'parentId' => $row['parent_id'] ?: null];
        }

        return $out;
    }

    // --- review ---------------------------------------------------------------------------

    /**
     * Own preview and the moderator's queue read the same snapshot. The copy is written under the
     * lock of the project row and cut against what is private at that moment, so an entry or a
     * photo made private while the author was submitting never reaches the queue.
     */
    public function submit(string $projectId, string $customerId, array $snapshot, bool $indexable = false): bool
    {
        $bin = Uuid::fromHexToBytes($projectId);

        return (bool) $this->db->transactional(function () use ($bin, $projectId, $customerId, $snapshot): bool {
            $locked = $this->db->fetchAssociative(
                'SELECT `id` FROM `hollywool_project` WHERE `id` = :i AND `customer_id` = :c AND `hidden_at` IS NULL FOR UPDATE',
                ['i' => $bin, 'c' => Uuid::fromHexToBytes($customerId)],
            );
            if ($locked === false) {
                return false;
            }
            [$privateUpdates, $privatePhotos] = $this->privateIds($projectId);
            $snapshot = ProjectSnapshot::withoutPrivate($snapshot, $privateUpdates, $privatePhotos);
            if (ProjectSnapshot::readiness($snapshot) !== null) {
                return false;
            }

            return $this->db->executeStatement(
                'UPDATE `hollywool_project` SET `pending_revision` = :r, `review_state` = \'pending\', `decision_note` = NULL, `updated_at` = :n
                 WHERE `id` = :i AND `customer_id` = :c AND `hidden_at` IS NULL',
                ['r' => json_encode($snapshot, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), 'n' => self::now(), 'i' => $bin, 'c' => Uuid::fromHexToBytes($customerId)],
            ) === 1;
        });
    }

    /**
     * Ids of the entries and photos that are private right now.
     *
     * @return array{0:list<string>,1:list<string>}
     */
    private function privateIds(string $projectId): array
    {
        $bin = Uuid::fromHexToBytes($projectId);
        $hex = static fn (array $ids): array => array_values(array_map(static fn ($b) => Uuid::fromBytesToHex((string) $b), $ids));

        return [
            $hex($this->db->fetchFirstColumn('SELECT `id` FROM `hollywool_project_update` WHERE `project_id` = :i AND `is_public` = 0', ['i' => $bin])),
            $hex($this->db->fetchFirstColumn('SELECT `id` FROM `hollywool_project_photo` WHERE `project_id` = :i AND `is_public` = 0', ['i' => $bin])),
        ];
    }

    /** Back to private at once: the published copy, its photos and the search signal go. */
    public function withdraw(string $projectId, string $customerId): bool
    {
        $project = $this->findOwned($projectId, $customerId);
        if ($project === null) {
            return false;
        }
        $this->unpublish($projectId, 'none', null);

        return true;
    }

    private function unpublish(string $projectId, string $reviewState, ?string $note): void
    {
        $bin = Uuid::fromHexToBytes($projectId);
        $this->db->executeStatement(
            'UPDATE `hollywool_project` SET `published_revision` = NULL, `pending_revision` = NULL, `published_state` = NULL,
                    `published_pattern_id` = NULL, `published_score` = 0, `published_at` = NULL, `review_state` = :s,
                    `decision_note` = :note, `updated_at` = :n WHERE `id` = :i',
            ['s' => $reviewState, 'note' => $note, 'n' => self::now(), 'i' => $bin],
        );
    }

    /** @return list<array<string,mixed>> */
    public function pendingQueue(): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT `id`, `title`, `sales_channel_id`, `updated_at`, `pending_revision`, `published_at`
             FROM `hollywool_project` WHERE `review_state` = \'pending\' ORDER BY `updated_at` ASC, `id`',
        );

        return array_map(fn (array $r) => $this->hexRow($r, ['id', 'sales_channel_id']), $rows);
    }

    public function findAny(string $projectId): ?array
    {
        if (!Uuid::isValid($projectId)) {
            return null;
        }
        $row = $this->db->fetchAssociative('SELECT * FROM `hollywool_project` WHERE `id` = :i', ['i' => Uuid::fromHexToBytes($projectId)]);

        return $row === false ? null : $this->hexRow($row, self::PROJECT_IDS);
    }

    public function approve(string $projectId, bool $indexable): bool
    {
        if (!Uuid::isValid($projectId)) {
            return false;
        }
        $bin = Uuid::fromHexToBytes($projectId);

        return (bool) $this->db->transactional(function () use ($bin, $projectId, $indexable): bool {
            // The copy is read under the row lock: a revoke that ran first has already cut it.
            $project = $this->db->fetchAssociative('SELECT * FROM `hollywool_project` WHERE `id` = :i FOR UPDATE', ['i' => $bin]);
            if ($project === false) {
                return false;
            }
            $project = $this->hexRow($project, self::PROJECT_IDS);
            if ($project['review_state'] !== 'pending' || $project['pending_revision'] === null) {
                return false;
            }
            $snapshot = json_decode((string) $project['pending_revision'], true, 512, \JSON_THROW_ON_ERROR);
            if (ProjectSnapshot::readiness($snapshot) !== null) {
                return false;
            }
            $slug = $project['public_slug'] ?: ProjectText::slug((string) $snapshot['title'], $projectId);
            $this->db->executeStatement(
                'UPDATE `hollywool_project` SET `published_revision` = `pending_revision`, `pending_revision` = NULL, `review_state` = \'none\',
                        `decision_note` = NULL, `published_state` = :st, `published_pattern_id` = :pat, `published_score` = :sc,
                        `published_at` = :n, `public_slug` = :slug, `indexable` = :ix, `hidden_at` = NULL, `updated_at` = :n WHERE `id` = :i',
                [
                    'st' => (string) $snapshot['state'],
                    'pat' => $this->nullableBin($snapshot['patternProductId'] ?? null),
                    'sc' => ProjectSnapshot::score($snapshot),
                    'n' => self::now(),
                    'slug' => $slug,
                    'ix' => $indexable ? 1 : 0,
                    'i' => $bin,
                ],
            );

            return true;
        });
    }

    public function returnToAuthor(string $projectId, string $note): bool
    {
        $project = $this->findAny($projectId);
        if ($project === null || $project['review_state'] !== 'pending') {
            return false;
        }
        $this->db->executeStatement(
            'UPDATE `hollywool_project` SET `pending_revision` = NULL, `review_state` = \'returned\', `decision_note` = :note, `updated_at` = :n WHERE `id` = :i',
            ['note' => mb_substr($note, 0, 500), 'n' => self::now(), 'i' => Uuid::fromHexToBytes($projectId)],
        );

        return true;
    }

    /** Hidden by the moderator: gone from the gallery and the product page, the author keeps the draft. */
    public function hide(string $projectId, string $note): bool
    {
        if ($this->findAny($projectId) === null) {
            return false;
        }
        $this->unpublish($projectId, 'returned', mb_substr($note, 0, 500));
        $this->db->executeStatement('UPDATE `hollywool_project` SET `hidden_at` = :n WHERE `id` = :i', ['n' => self::now(), 'i' => Uuid::fromHexToBytes($projectId)]);

        return true;
    }

    // --- public side -----------------------------------------------------------------------

    /**
     * One server projection feeds the list, the count and the product-page block, so the
     * numbers always agree (V55 "one selection").
     *
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public function gallery(string $salesChannelId, ?string $state, ?string $patternProductId, string $sort, int $page): array
    {
        $where = ['p.`sales_channel_id` = :s', 'p.`published_revision` IS NOT NULL', 'p.`hidden_at` IS NULL'];
        $params = ['s' => Uuid::fromHexToBytes($salesChannelId)];
        $types = [];
        if ($state !== null) {
            $where[] = 'p.`published_state` = :st';
            $params['st'] = $state;
        }
        if ($patternProductId !== null && Uuid::isValid($patternProductId)) {
            $where[] = $this->familyCondition($this->patternFamily($patternProductId), $params);
        }
        $whereSql = implode(' AND ', $where);
        $total = (int) $this->db->fetchOne("SELECT COUNT(*) FROM `hollywool_project` p WHERE $whereSql", $params, $types);

        // Equal keys fall back to the id, so the order is stable between pages.
        $order = $sort === 'new'
            ? 'p.`published_at` DESC, p.`id` ASC'
            : 'p.`published_score` DESC, p.`published_at` DESC, p.`id` ASC';
        $page = max(1, $page);
        $rows = $this->db->fetchAllAssociative(
            "SELECT p.`id`, p.`public_slug`, p.`published_revision`, p.`published_at`, p.`language_id`,
                    (SELECT COUNT(*) FROM `hollywool_project_reaction` r WHERE r.`project_id` = p.`id`) AS reactions
             FROM `hollywool_project` p WHERE $whereSql ORDER BY $order LIMIT " . self::PAGE_SIZE . ' OFFSET ' . (($page - 1) * self::PAGE_SIZE),
            $params,
            $types,
        );

        return ['items' => $this->hydratePublic($rows), 'total' => $total];
    }

    /** Both the parent and its variants count as "this pattern" / "this yarn". @return list<string> hex ids */
    private function patternFamily(string $productId): array
    {
        $bin = Uuid::fromHexToBytes($productId);
        $ids = [$bin];
        $parent = $this->db->fetchOne('SELECT `parent_id` FROM `product` WHERE `id` = :i AND `version_id` = :v', ['i' => $bin, 'v' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)]);
        if ($parent) {
            $ids[] = $parent;
        }
        $children = $this->db->fetchFirstColumn('SELECT `id` FROM `product` WHERE `parent_id` IN (:p) AND `version_id` = :v', ['p' => $ids, 'v' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)], ['p' => ArrayParameterType::BINARY]);

        return array_values(array_unique(array_map('bin2hex', [...$ids, ...$children])));
    }

    /**
     * A work belongs to a product family when its published copy names a family member as
     * the pattern or as a material. The published JSON is the only source, so a draft
     * material that was never approved cannot attach a work to a product.
     *
     * @param list<string> $family hex ids
     */
    private function familyCondition(array $family, array &$params): string
    {
        $parts = [];
        foreach ($family as $i => $hex) {
            $params['fam' . $i] = '%"productId":"' . $hex . '"%';
            $params['fampat' . $i] = '%"patternProductId":"' . $hex . '"%';
            $parts[] = 'p.`published_revision` LIKE :fam' . $i . ' OR p.`published_revision` LIKE :fampat' . $i;
        }

        return '(' . implode(' OR ', $parts) . ')';
    }

    /** @return list<array<string,mixed>> */
    public function forProduct(string $salesChannelId, string $productId, int $limit = 3): array
    {
        $params = ['s' => Uuid::fromHexToBytes($salesChannelId)];
        $cond = $this->familyCondition($this->patternFamily($productId), $params);
        $rows = $this->db->fetchAllAssociative(
            'SELECT p.`id`, p.`public_slug`, p.`published_revision`, p.`published_at`, p.`language_id`,
                    (SELECT COUNT(*) FROM `hollywool_project_reaction` r WHERE r.`project_id` = p.`id`) AS reactions
             FROM `hollywool_project` p
             WHERE p.`sales_channel_id` = :s AND p.`published_revision` IS NOT NULL AND p.`hidden_at` IS NULL AND ' . $cond . '
             ORDER BY p.`published_score` DESC, p.`published_at` DESC, p.`id` ASC LIMIT ' . max(1, $limit),
            $params,
        );

        return $this->hydratePublic($rows);
    }

    public function countForProduct(string $salesChannelId, string $productId): int
    {
        $params = ['s' => Uuid::fromHexToBytes($salesChannelId)];
        $cond = $this->familyCondition($this->patternFamily($productId), $params);

        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM `hollywool_project` p
             WHERE p.`sales_channel_id` = :s AND p.`published_revision` IS NOT NULL AND p.`hidden_at` IS NULL AND ' . $cond,
            $params,
        );
    }

    public function publishedCount(string $salesChannelId): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM `hollywool_project` WHERE `sales_channel_id` = :s AND `published_revision` IS NOT NULL AND `hidden_at` IS NULL',
            ['s' => Uuid::fromHexToBytes($salesChannelId)],
        );
    }

    /** @param list<array<string,mixed>> $rows @return list<array<string,mixed>> */
    private function hydratePublic(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $snapshot = json_decode((string) $row['published_revision'], true) ?: [];
            $out[] = [
                'id' => Uuid::fromBytesToHex($row['id']),
                'slug' => $row['public_slug'],
                'publishedAt' => $row['published_at'],
                'languageId' => isset($row['language_id']) ? Uuid::fromBytesToHex($row['language_id']) : null,
                'reactions' => (int) $row['reactions'],
                'snapshot' => $snapshot,
                'coverPhotoId' => $snapshot['photoIds'][0] ?? null,
            ];
        }

        return $out;
    }

    public function publicBySlug(string $salesChannelId, string $slug): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT p.`id`, p.`public_slug`, p.`published_revision`, p.`published_at`, p.`language_id`, p.`indexable`,
                    (SELECT COUNT(*) FROM `hollywool_project_reaction` r WHERE r.`project_id` = p.`id`) AS reactions
             FROM `hollywool_project` p
             WHERE p.`public_slug` = :slug AND p.`sales_channel_id` = :s AND p.`published_revision` IS NOT NULL AND p.`hidden_at` IS NULL',
            ['slug' => $slug, 's' => Uuid::fromHexToBytes($salesChannelId)],
        );
        if ($row === false) {
            return null;
        }
        $item = $this->hydratePublic([$row])[0];
        // Belt and braces: whatever the copy still holds, an entry or photo that is private now is not shown.
        [$privateUpdates, $privatePhotos] = $this->privateIds($item['id']);
        if ($privateUpdates !== [] || $privatePhotos !== []) {
            $item['snapshot'] = ProjectSnapshot::withoutPrivate($item['snapshot'], $privateUpdates, $privatePhotos);
            $item['coverPhotoId'] = $item['snapshot']['photoIds'][0] ?? null;
        }
        $item['indexable'] = (bool) $row['indexable'];

        return $item;
    }

    /**
     * A photo is served to a guest only while it is in the published copy of its visible work,
     * the gallery is on and the channel matches. The owner always gets his own file.
     */
    public function photoFile(string $photoId, ?string $customerId, ?string $salesChannelId = null, bool $galleryOn = true): ?array
    {
        if (!Uuid::isValid($photoId)) {
            return null;
        }
        $row = $this->db->fetchAssociative(
            'SELECT ph.`file_name`, ph.`alt`, p.`customer_id`, p.`sales_channel_id`, p.`hidden_at`, p.`published_revision`
             FROM `hollywool_project_photo` ph
             JOIN `hollywool_project` p ON p.`id` = ph.`project_id`
             WHERE ph.`id` = :i',
            ['i' => Uuid::fromHexToBytes($photoId)],
        );
        if ($row === false) {
            return null;
        }
        $isOwner = $customerId !== null && Uuid::fromBytesToHex($row['customer_id']) === $customerId;
        // A guest gets the file only while the gallery is on and the work belongs to this channel.
        $isPublic = $galleryOn && self::guestMaySee($row, $photoId)
            && ($salesChannelId === null || Uuid::fromBytesToHex((string) $row['sales_channel_id']) === $salesChannelId);
        if (!$isOwner && !$isPublic) {
            return null;
        }

        return ['file' => $row['file_name'], 'public' => $isPublic];
    }

    /**
     * The only rule for a guest: the photo is in the published copy of a visible work. Flags on the
     * photo or its entry do not decide; a revoke cuts the copy under the row lock.
     *
     * @param array<string,mixed> $row photoFile() row
     */
    public static function guestMaySee(array $row, string $photoId): bool
    {
        if ($row['hidden_at'] !== null || empty($row['published_revision'])) {
            return false;
        }
        $snapshot = json_decode((string) $row['published_revision'], true);

        return \is_array($snapshot) && \in_array($photoId, $snapshot['photoIds'] ?? [], true);
    }

    // --- reactions and comments -------------------------------------------------------------

    public function toggleReaction(string $projectId, string $customerId): bool
    {
        $keys = ['p' => Uuid::fromHexToBytes($projectId), 'c' => Uuid::fromHexToBytes($customerId)];
        $removed = $this->db->executeStatement('DELETE FROM `hollywool_project_reaction` WHERE `project_id` = :p AND `customer_id` = :c', $keys);
        if ($removed > 0) {
            return false;
        }
        $this->db->executeStatement('INSERT IGNORE INTO `hollywool_project_reaction` (`project_id`, `customer_id`, `created_at`) VALUES (:p, :c, :n)', $keys + ['n' => self::now()]);

        return true;
    }

    public function hasReacted(string $projectId, ?string $customerId): bool
    {
        if ($customerId === null) {
            return false;
        }

        return (bool) $this->db->fetchOne(
            'SELECT 1 FROM `hollywool_project_reaction` WHERE `project_id` = :p AND `customer_id` = :c',
            ['p' => Uuid::fromHexToBytes($projectId), 'c' => Uuid::fromHexToBytes($customerId)],
        );
    }

    /** One level of replies: a reply to a reply attaches to the top comment. */
    public function addComment(string $projectId, ?string $parentId, string $customerId, string $pseudonym, string $body): ?string
    {
        $recent = (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM `hollywool_project_comment` WHERE `customer_id` = :c AND `created_at` > :t',
            ['c' => Uuid::fromHexToBytes($customerId), 't' => (new \DateTimeImmutable('-1 hour'))->format(Defaults::STORAGE_DATE_TIME_FORMAT)],
        );
        if ($recent >= self::COMMENTS_PER_HOUR) {
            return null;
        }
        $parentBin = null;
        if ($parentId !== null && Uuid::isValid($parentId)) {
            $parent = $this->db->fetchAssociative(
                'SELECT `id`, `parent_id` FROM `hollywool_project_comment` WHERE `id` = :i AND `project_id` = :p AND `state` = \'visible\'',
                ['i' => Uuid::fromHexToBytes($parentId), 'p' => Uuid::fromHexToBytes($projectId)],
            );
            if ($parent !== false) {
                $parentBin = $parent['parent_id'] ?? $parent['id'];
            }
        }
        $id = Uuid::randomHex();
        $this->db->insert('hollywool_project_comment', [
            'id' => Uuid::fromHexToBytes($id),
            'project_id' => Uuid::fromHexToBytes($projectId),
            'parent_id' => $parentBin,
            'customer_id' => Uuid::fromHexToBytes($customerId),
            'pseudonym' => $pseudonym,
            'body' => $body,
            'created_at' => self::now(),
        ]);

        return $id;
    }

    /** Chronological, top comments with their replies. @return list<array<string,mixed>> */
    public function comments(string $projectId): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT `id`, `parent_id`, `pseudonym`, `body`, `created_at` FROM `hollywool_project_comment`
             WHERE `project_id` = :p AND `state` = \'visible\' ORDER BY `created_at` ASC, `id` ASC',
            ['p' => Uuid::fromHexToBytes($projectId)],
        );
        $top = [];
        $replies = [];
        foreach ($rows as $row) {
            $item = ['id' => Uuid::fromBytesToHex($row['id']), 'pseudonym' => $row['pseudonym'], 'body' => $row['body'], 'createdAt' => $row['created_at'], 'replies' => []];
            if ($row['parent_id'] === null) {
                $top[$item['id']] = $item;
            } else {
                $replies[Uuid::fromBytesToHex($row['parent_id'])][] = $item;
            }
        }
        foreach ($replies as $parentId => $list) {
            if (isset($top[$parentId])) {
                $top[$parentId]['replies'] = $list;
            }
        }

        return array_values($top);
    }

    public function report(string $projectId, ?string $commentId, string $customerId, string $reason): void
    {
        $this->db->insert('hollywool_project_report', [
            'id' => Uuid::fromHexToBytes(Uuid::randomHex()),
            'project_id' => Uuid::fromHexToBytes($projectId),
            'comment_id' => $this->nullableBin($commentId),
            'customer_id' => Uuid::fromHexToBytes($customerId),
            'reason' => $reason,
            'created_at' => self::now(),
        ]);
    }

    public function hideComment(string $commentId): bool
    {
        return $this->db->executeStatement('UPDATE `hollywool_project_comment` SET `state` = \'hidden\' WHERE `id` = :i', ['i' => Uuid::fromHexToBytes($commentId)]) > 0;
    }

    /** @return list<array<string,mixed>> */
    public function openReports(): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT `id`, `project_id`, `comment_id`, `reason`, `created_at` FROM `hollywool_project_report` WHERE `resolved_at` IS NULL ORDER BY `created_at` ASC'
        );

        return array_map(fn (array $r) => $this->hexRow($r, ['id', 'project_id', 'comment_id']), $rows);
    }

    public function resolveReport(string $reportId): void
    {
        $this->db->executeStatement('UPDATE `hollywool_project_report` SET `resolved_at` = :n WHERE `id` = :i', ['n' => self::now(), 'i' => Uuid::fromHexToBytes($reportId)]);
    }
}
