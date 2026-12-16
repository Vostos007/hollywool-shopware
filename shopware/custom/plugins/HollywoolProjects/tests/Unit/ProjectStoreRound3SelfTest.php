<?php declare(strict_types=1);

// Review round 3 (wave 8): a guest gets a photo only from the published copy, and the revoke is
// one step under the row lock; the "in stock" analogue is a concrete sellable variant. Every check
// fails on the code before the fix.
require_once __DIR__ . '/FrameworkStubs.php';
require_once __DIR__ . '/../../src/Service/ProjectText.php';
require_once __DIR__ . '/../../src/Service/ProjectSnapshot.php';
require_once __DIR__ . '/../../src/Service/ProjectStore.php';
require_once __DIR__ . '/../../src/Service/RestockAnalogs.php';

use Doctrine\DBAL\Connection;
use Hollywool\Projects\Service\ProjectStore;
use Hollywool\Projects\Service\RestockAnalogs;

$failures = [];
$check = static function (string $name, bool $ok) use (&$failures): void {
    if (!$ok) {
        $failures[] = $name;
    }
};
$hex = static fn (): string => bin2hex(random_bytes(16));
$kinds = static fn (Connection $c): array => array_map(static fn (array $s) => $s[0], $c->statements);

$project = $hex();
$photoX = $hex();
$photoY = $hex();
$photo = static fn (string $id): array => ['id' => $id, 'updateId' => null, 'alt' => '', 'width' => 1, 'height' => 1];
$snapshot = [
    'title' => 'Sweater', 'pseudonym' => 'Anna', 'state' => 'done', 'patternProductId' => null, 'materials' => [['productId' => $hex()]],
    'updates' => [], 'photoIds' => [$photoX, $photoY], 'photos' => [$photo($photoX), $photo($photoY)],
];
$json = json_encode($snapshot, JSON_THROW_ON_ERROR);
$guestSees = static function (?string $copy, string $id): bool {
    return ProjectStore::guestMaySee(['hidden_at' => null, 'published_revision' => $copy], $id);
};

// --- P1: the lock comes first, the flag and the cut follow inside the same transaction ------------
$db = new Connection();
$store = new ProjectStore($db);
$db->row = ['published_revision' => $json, 'pending_revision' => null, 'review_state' => 'none'];
$store->setPhotoPublic($project, $photoX, false);
$k = $kinds($db);
$flag = null;
foreach ($k as $i => $sql) {
    if (str_contains($sql, '`hollywool_project_photo` SET `is_public`')) {
        $flag = $i;
    }
}
$check('revoke: the transaction opens before the flag changes', $flag !== null && array_search('BEGIN', $k, true) < $flag);
$check('revoke: the flag change is before COMMIT', $flag !== null && $flag < array_search('COMMIT', $k, true));
$check('revoke: the project row is locked before the flag', str_contains($db->reads[0][0], 'FOR UPDATE'));
$check('revoke: no per-photo published flag is written', !str_contains(implode("\n", $k), '`is_published`'));

// --- P1: revoke, then approve, then the author makes it public again: the guest gets nothing -----
// Order 1: the revoke came first and cut the waiting copy; approval publishes that cut copy.
$db = new Connection();
$store = new ProjectStore($db);
$db->row = ['published_revision' => null, 'pending_revision' => $json, 'review_state' => 'pending'];
$store->setPhotoPublic($project, $photoX, false);
$published = $db->row['pending_revision']; // approve copies pending to published
$store->setPhotoPublic($project, $photoX, true); // public again, nothing moderated
$check('order revoke->approve: the photo is not in the copy a guest reads', !$guestSees($published, $photoX) && $guestSees($published, $photoY));
// Order 2: approval came first (photo in the published copy), the revoke cut it afterwards.
$db = new Connection();
$store = new ProjectStore($db);
$db->row = ['published_revision' => $json, 'pending_revision' => null, 'review_state' => 'none'];
$store->setPhotoPublic($project, $photoX, false);
$store->setPhotoPublic($project, $photoX, true);
$check('order approve->revoke: still not served after "public again"', !$guestSees($db->row['published_revision'], $photoX) && $guestSees($db->row['published_revision'], $photoY));

// A guest never gets a photo by its flags: a copy without it is a 404 whatever the row says.
$check('guest: flags set, photo not in the copy -> hidden', !ProjectStore::guestMaySee(['is_published' => 1, 'is_public' => 1, 'update_public' => null, 'hidden_at' => null, 'published_revision' => json_encode(['photoIds' => []])], $photoX));

// --- P2: the analogue is a concrete sellable variant, link and price from it ----------------------
$entity = static fn (string $id, int $stock) => new class($id, $stock) {
    public function __construct(public string $id, private int $stock)
    {
    }

    public function getAvailableStock(): int
    {
        return $this->stock;
    }
};
$parent = $entity('parent', 0);
$variant = $entity('variant', 5);
$check('analogue: sold-out parent is replaced by its sellable variant', RestockAnalogs::pick(['parent'], ['parent' => $parent], 3, ['parent' => $variant]) === [$variant]);
$stocked = $entity('stocked-parent', 9);
$check('analogue: a parent with stock still leads to its sellable variant', RestockAnalogs::pick(['stocked-parent'], ['stocked-parent' => $stocked], 3, ['stocked-parent' => $variant]) === [$variant]);
$check('analogue: no variant and no stock -> dropped', RestockAnalogs::pick(['parent'], ['parent' => $parent]) === []);

if ($failures !== []) {
    fwrite(STDERR, 'FAILED: ' . implode(', ', $failures) . "\n");
    exit(1);
}
echo "ok\n";
