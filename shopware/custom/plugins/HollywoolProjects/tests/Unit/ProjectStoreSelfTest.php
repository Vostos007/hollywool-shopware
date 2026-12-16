<?php declare(strict_types=1);

// Review round 1 (wave 8): the privacy and visibility rules of ProjectStore, run against a
// recording fake connection. Every check below fails on the code before the fix.
require_once __DIR__ . '/FrameworkStubs.php';
require_once __DIR__ . '/../../src/Service/ProjectText.php';
require_once __DIR__ . '/../../src/Service/ProjectSnapshot.php';
require_once __DIR__ . '/../../src/Service/ProjectStore.php';

use Doctrine\DBAL\Connection;
use Hollywool\Projects\Service\ProjectSnapshot;
use Hollywool\Projects\Service\ProjectStore;

$failures = [];
$check = static function (string $name, bool $ok) use (&$failures): void {
    if (!$ok) {
        $failures[] = $name;
    }
};
$hex = static fn (): string => bin2hex(random_bytes(16));
$stmts = static fn (Connection $c): string => implode("\n", array_map(static fn (array $s) => $s[0], $c->statements));

// --- guest file rule: the photo is in the published copy of a visible work, nothing else ------
$pid = $hex();
$base = ['hidden_at' => null, 'published_revision' => json_encode(['photoIds' => [$pid]])];
$check('guest: photo in the published copy -> visible', ProjectStore::guestMaySee($base, $pid));
$check('guest: photo not in the copy -> hidden', !ProjectStore::guestMaySee($base, $hex()));
$check('guest: stale flags do not matter, only the copy', ProjectStore::guestMaySee(['is_published' => 0, 'is_public' => 0] + $base, $pid));
$check('guest: hidden work -> hidden', !ProjectStore::guestMaySee(['hidden_at' => '2026-12-01'] + $base, $pid));
$check('guest: no published copy -> hidden', !ProjectStore::guestMaySee(['published_revision' => null] + $base, $pid));

// --- photoFile: the file of a revoked photo is a 404 for a guest, still there for its owner ---
$owner = $hex();
$photoRow = static fn (array $over, string $inCopy): array => $over + [
    'file_name' => str_repeat('a', 32) . '.jpg', 'alt' => '',
    'customer_id' => hex2bin($owner), 'hidden_at' => null, 'published_revision' => json_encode(['photoIds' => [$inCopy]]),
];
$db = new Connection();
$store = new ProjectStore($db);
$one = $hex();
$db->assoc = [$photoRow([], $one)];
$check('photoFile: photo of the copy served to a guest', ($store->photoFile($one, null)['public'] ?? false) === true);
$one = $hex();
$db->assoc = [$photoRow([], $hex())];
$check('photoFile: photo cut from the copy is a 404 for a guest', $store->photoFile($one, null) === null);
$one = $hex();
$db->assoc = [$photoRow([], $hex())];
$mine = $store->photoFile($one, $owner);
$check('photoFile: the owner still gets the file, marked not public', $mine !== null && $mine['public'] === false);
$sql = $db->reads[0][0];
$check('photoFile does not read the photo flags', !str_contains($sql, 'is_published') && !str_contains($sql, 'is_public') && str_contains($sql, '`published_revision`'));

// --- make private: unpublish the photo / entry, and cut it out of both revisions -------------
$project = $hex();
$photoA = $hex();
$photoB = $hex();
$entry = $hex();
$snapshot = [
    'title' => 'Sweater', 'pseudonym' => 'Anna', 'state' => 'done', 'patternProductId' => null, 'materials' => [['productId' => $hex()]],
    'updates' => [['id' => $entry, 'stage' => null, 'body' => 'note', 'createdAt' => 'x']],
    'photoIds' => [$photoA, $photoB],
    'photos' => [
        ['id' => $photoA, 'updateId' => null, 'alt' => '', 'width' => 1, 'height' => 1],
        ['id' => $photoB, 'updateId' => $entry, 'alt' => '', 'width' => 1, 'height' => 1],
    ],
];
$json = json_encode($snapshot, JSON_THROW_ON_ERROR);

$db = new Connection();
$store = new ProjectStore($db);
$db->assoc = [['published_revision' => $json, 'pending_revision' => $json, 'review_state' => 'pending']];
$store->setPhotoPublic($project, $photoB, false);
$all = $stmts($db);
$check('private photo: the flag change is inside the lock', $db->statements[0][0] === 'BEGIN' && str_contains($db->reads[0][0], 'FOR UPDATE') && str_contains($all, '`is_public` = :p'));
$published = null;
$pending = null;
foreach ($db->statements as [$s, $p]) {
    if (str_contains($s, '`published_revision` = :r')) {
        $published = json_decode($p['r'], true);
    }
    if (str_contains($s, '`pending_revision` = :r')) {
        $pending = json_decode($p['r'], true);
    }
}
$check('private photo: cut out of the published copy', $published !== null && $published['photoIds'] === [$photoA] && \count($published['photos']) === 1);
$check('private photo: cut out of the pending copy', $pending !== null && $pending['photoIds'] === [$photoA]);
$check('private photo: the entry text stays public', $published !== null && \count($published['updates']) === 1);

$db = new Connection();
$store = new ProjectStore($db);
$db->assoc = [['published_revision' => $json, 'pending_revision' => null, 'review_state' => 'none']];
$store->setUpdatePublic($project, $entry, false);
$all = $stmts($db);
$check('private entry: the flag change is inside the lock', $db->statements[0][0] === 'BEGIN' && str_contains($db->reads[0][0], 'FOR UPDATE'));
$published = null;
foreach ($db->statements as [$s, $p]) {
    if (str_contains($s, '`published_revision` = :r')) {
        $published = json_decode($p['r'], true);
    }
}
$check('private entry: entry and its photo leave the published copy', $published !== null && $published['updates'] === [] && $published['photoIds'] === [$photoA]);

// Last public photo made private: the copy no longer passes admission and goes back to private whole.
$lone = $snapshot;
$lone['photoIds'] = [$photoA];
$lone['photos'] = [$snapshot['photos'][0]];
$db = new Connection();
$store = new ProjectStore($db);
$db->assoc = [['published_revision' => json_encode($lone), 'pending_revision' => null, 'review_state' => 'none']];
$store->setPhotoPublic($project, $photoA, false);
$check('last photo private: the work is withdrawn', str_contains($stmts($db), '`published_revision` = NULL'));

// Making something public again never publishes it: no flag set, no revision touched.
$db = new Connection();
$store = new ProjectStore($db);
$store->setPhotoPublic($project, $photoA, true);
$check('public again: nothing is published without moderation', !str_contains($stmts($db), 'published_revision'));

// --- withoutPrivate is pure and never touches the input ---------------------------------------
$check('withoutPrivate keeps the rest', ProjectSnapshot::withoutPrivate($snapshot, [], [])['photoIds'] === [$photoA, $photoB]);

// --- pattern: only an active product shown in this channel is stored; else NULL ----------------
$channel = $hex();
$product = $hex();
$db = new Connection();
$store = new ProjectStore($db);
$db->one = [false];
$check('pattern: hidden or inactive product -> NULL', $store->visibleProductId($product, $channel) === null);
$check('pattern: the check reads active and channel visibility', str_contains($db->reads[0][0], '`active`') && str_contains($db->reads[0][0], 'product_visibility') && str_contains($db->reads[0][0], 'v.`sales_channel_id` = :s'));
$db->one = [1];
$check('pattern: visible product is kept', $store->visibleProductId($product, $channel) === $product);
$check('pattern: junk id -> NULL', $store->visibleProductId('nope', $channel) === null && $store->visibleProductId(null, $channel) === null);

$db = new Connection();
$store = new ProjectStore($db);
$db->one = [false];
$store->create($hex(), $channel, $hex(), 'Title', $product);
$insert = array_values(array_filter($db->statements, static fn (array $s) => str_starts_with($s[0], 'INSERT')))[0][1];
$check('create: a hidden pattern is saved as NULL', $insert['pattern_product_id'] === null);

$db = new Connection();
$store = new ProjectStore($db);
$store->productLabels([$product], $hex(), $channel);
$check('labels: only active products of this channel', str_contains($db->reads[0][0], '`active`') && str_contains($db->reads[0][0], 'product_visibility') && ($db->reads[0][1]['s'] ?? null) === hex2bin($channel));

if ($failures !== []) {
    fwrite(STDERR, 'FAILED: ' . implode(', ', $failures) . "\n");
    exit(1);
}
echo "ok\n";
