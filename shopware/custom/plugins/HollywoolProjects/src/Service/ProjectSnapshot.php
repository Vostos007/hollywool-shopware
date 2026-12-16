<?php declare(strict_types=1);

namespace Hollywool\Projects\Service;

/**
 * Builds the revision a moderator reviews and the gallery shows. Only what the author
 * ticked as public goes in: a private diary entry or photo never reaches the snapshot, so
 * it can never reach the public page, the preview or the search results.
 */
final class ProjectSnapshot
{
    /**
     * @param array{title:string,progress_state:string,pattern_product_id:?string} $project hex ids
     * @param list<array{id:string,stage:?string,body:string,is_public:int|bool,created_at:string}> $updates
     * @param list<array{id:string,update_id:?string,alt:?string,width?:int|string,height?:int|string,is_public:int|bool}> $photos
     * @param list<array{product_id:?string,custom_label:?string,quantity:?int,unit:?string}> $materials
     *
     * @return array<string,mixed>
     */
    public static function build(array $project, string $pseudonym, array $updates, array $photos, array $materials): array
    {
        $publicUpdates = [];
        $publicUpdateIds = [];
        foreach ($updates as $update) {
            if (!(bool) $update['is_public']) {
                continue;
            }
            $publicUpdateIds[$update['id']] = true;
            $publicUpdates[] = [
                'id' => $update['id'],
                'stage' => $update['stage'],
                'body' => $update['body'],
                'createdAt' => $update['created_at'],
            ];
        }

        $photoIds = [];
        $photoMeta = [];
        foreach ($photos as $photo) {
            if (!(bool) $photo['is_public']) {
                continue;
            }
            $parent = $photo['update_id'] ?? null;
            // A photo of a private diary entry stays private even if its own flag is set.
            if ($parent !== null && !isset($publicUpdateIds[$parent])) {
                continue;
            }
            $photoIds[] = $photo['id'];
            $photoMeta[$photo['id']] = ['id' => $photo['id'], 'updateId' => $parent, 'alt' => $photo['alt'] ?? '', 'width' => (int) ($photo['width'] ?? 0), 'height' => (int) ($photo['height'] ?? 0)];
        }

        $publicMaterials = [];
        foreach ($materials as $material) {
            $publicMaterials[] = [
                'productId' => $material['product_id'] ?? null,
                'label' => $material['custom_label'] ?? null,
                'quantity' => isset($material['quantity']) ? (int) $material['quantity'] : null,
                'unit' => $material['unit'] ?? null,
            ];
        }

        return [
            'title' => $project['title'],
            'pseudonym' => $pseudonym,
            'state' => $project['progress_state'],
            'patternProductId' => $project['pattern_product_id'] ?? null,
            'materials' => $publicMaterials,
            'updates' => $publicUpdates,
            'photoIds' => $photoIds,
            'photos' => array_values($photoMeta),
        ];
    }

    /**
     * The copy without what the author just made private: the diary entries named in
     * $updateIds, the photos named in $photoIds and every photo that hangs on one of those
     * entries. Used on the published and the pending revision, so a revoked item leaves the
     * public page at once instead of waiting for the next moderation round.
     *
     * @param array<string,mixed> $snapshot
     * @param list<string>        $updateIds
     * @param list<string>        $photoIds
     *
     * @return array<string,mixed>
     */
    public static function withoutPrivate(array $snapshot, array $updateIds, array $photoIds): array
    {
        $snapshot['updates'] = array_values(array_filter(
            $snapshot['updates'] ?? [],
            static fn (array $u) => !\in_array($u['id'] ?? null, $updateIds, true),
        ));
        $snapshot['photos'] = array_values(array_filter(
            $snapshot['photos'] ?? [],
            static fn (array $p) => !\in_array($p['id'] ?? null, $photoIds, true)
                && !(($p['updateId'] ?? null) !== null && \in_array($p['updateId'], $updateIds, true)),
        ));
        $snapshot['photoIds'] = array_values(array_map(static fn (array $p) => $p['id'], $snapshot['photos']));

        return $snapshot;
    }

    /** Admission rule of the ТЗ: an original photo and a substantive note or a material. */
    public static function readiness(array $snapshot): ?string
    {
        if (trim((string) ($snapshot['title'] ?? '')) === '') {
            return 'title';
        }
        if (trim((string) ($snapshot['pseudonym'] ?? '')) === '') {
            return 'pseudonym';
        }
        if (($snapshot['photoIds'] ?? []) === []) {
            return 'photo';
        }
        if (($snapshot['materials'] ?? []) === [] && ($snapshot['updates'] ?? []) === []) {
            return 'content';
        }

        return null;
    }

    /** Helpful-first ordering key: materials and notes, not reactions. */
    public static function score(array $snapshot): int
    {
        return \count($snapshot['materials'] ?? []) * 2 + \count($snapshot['updates'] ?? []) + min(3, \count($snapshot['photoIds'] ?? []));
    }
}
