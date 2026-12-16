<?php declare(strict_types=1);

// Review round 2 (wave 8): revision writes run under the row lock, a private entry never comes
// back, and a guest gets a photo only from a live gallery of its own channel. Every check fails on
// the code before the fix.
require_once __DIR__ . '/FrameworkStubs.php';
require_once __DIR__ . '/../../src/Service/ProjectText.php';
require_once __DIR__ . '/../../src/Service/ProjectSnapshot.php';
require_once __DIR__ . '/../../src/Service/ProjectStore.php';

use Doctrine\DBAL\Connection;
use Hollywool\Projects\Service\ProjectStore;

$failures = [];
$check = static function (string $name, bool $ok) use (&$failures): void {
    if (!$ok) {
        $failures[] = $name;
    }
};
$hex = static fn (): string => bin2hex(random_bytes(16));
$stmts = static fn (Connection $c): string => implode("\n", array_map(static fn (array $s) => $s[0], $c->statements));

$project = $hex();
$photoA = $hex();
$photoB = $hex();
$photoC = $hex();
$entry = $hex();
$photo = static fn (string $id, ?string $update = null): array => ['id' => $id, 'updateId' => $update, 'alt' => '', 'width' => 1, 'height' => 1];
$snapshot = [
    'title' => 'Sweater', 'pseudonym' => 'Anna', 'state' => 'done', 'patternProductId' => null, 'materials' => [['productId' => $hex()]],
    'updates' => [['id' => $entry, 'stage' => null, 'body' => 'private words', 'createdAt' => 'x']],
    'photoIds' => [$photoA, $photoB, $photoC],
    'photos' => [$photo($photoA), $photo($photoB), $photo($photoC)],
];
$json = json_encode($snapshot, JSON_THROW_ON_ERROR);

// --- P1: two revokes, the second one starts from the copy the first one has read ---------------
$db = new Connection();
$store = new ProjectStore($db);
$db->row = ['published_revision' => $json, 'pending_revision' => $json, 'review_state' => 'pending'];
$db->interleave = static function () use ($store, $project, $photoA): void {
    $store->setPhotoPublic($project, $photoA, false);
};
$store->setPhotoPublic($project, $photoB, false);
$published = json_decode((string) $db->row['published_revision'], true);
$pending = json_decode((string) $db->row['pending_revision'], true);
$check('race: the published copy lost both photos', $published['photoIds'] === [$photoC]);
$check('race: the pending copy lost both photos', $pending['photoIds'] === [$photoC]);
$beginAt = array_search('BEGIN', array_column($db->statements, 0), true);
$check('race: a transaction was opened', $beginAt !== false);
$check('race: the locking read is in the reads list', (bool) array_filter($db->reads, static fn ($r) => str_contains($r[0], 'FOR UPDATE')));

// Same for an entry made private while a photo of the same work is made private.
$db = new Connection();
$store = new ProjectStore($db);
$db->row = ['published_revision' => $json, 'pending_revision' => null, 'review_state' => 'none'];
$db->interleave = static function () use ($store, $project, $entry): void {
    $store->setUpdatePublic($project, $entry, false);
};
$store->setPhotoPublic($project, $photoA, false);
$published = json_decode((string) $db->row['published_revision'], true);
$check('race: entry and photo are both gone from the published copy', $published['updates'] === [] && $published['photoIds'] === [$photoB, $photoC]);

// --- P1: submit under the lock, cut against what is private now ---------------------------------
$db = new Connection();
$store = new ProjectStore($db);
$db->assoc = [['id' => hex2bin($project)]];
$db->columns = [[hex2bin($entry)], [hex2bin($photoA)]];
$ok = $store->submit($project, $hex(), $snapshot);
$written = null;
foreach ($db->statements as [$s, $p]) {
    if (str_contains($s, '`pending_revision` = :r')) {
        $written = json_decode($p['r'], true);
    }
}
$check('submit: succeeds', $ok === true && $written !== null);
$check('submit: private entry and photo are cut from the queued copy', $written !== null && $written['updates'] === [] && $written['photoIds'] === [$photoB, $photoC]);
$check('submit: row is locked in a transaction', in_array('BEGIN', array_column($db->statements, 0), true) && (bool) array_filter($db->reads, static fn ($r) => str_contains($r[0], 'FOR UPDATE')));
$db = new Connection();
$store = new ProjectStore($db);
$check('submit: foreign or hidden project -> false, nothing written', $store->submit($project, $hex(), $snapshot) === false && !str_contains($stmts($db), 'pending_revision'));

// --- P1: approve reads the copy under the lock ---------------------------------------------------
$db = new Connection();
$store = new ProjectStore($db);
$db->assoc = [['id' => hex2bin($project), 'customer_id' => hex2bin($hex()), 'sales_channel_id' => hex2bin($hex()), 'language_id' => hex2bin($hex()), 'pattern_product_id' => null,
    'published_pattern_id' => null, 'review_state' => 'pending', 'pending_revision' => $json, 'public_slug' => 'sweater-1']];
$check('approve: publishes', $store->approve($project, false) === true);
$check('approve: the pending copy is read with FOR UPDATE inside a transaction', in_array('BEGIN', array_column($db->statements, 0), true) && (bool) array_filter($db->reads, static fn ($r) => str_contains($r[0], 'FOR UPDATE')));

// --- P1: the page shows no entry that is private now, whatever the copy still holds -------------
$db = new Connection();
$store = new ProjectStore($db);
$db->assoc = [['id' => hex2bin($project), 'public_slug' => 'sweater-1', 'published_revision' => $json, 'published_at' => 'x', 'language_id' => hex2bin($hex()), 'indexable' => 1, 'reactions' => 0]];
$db->columns = [[hex2bin($entry)], [hex2bin($photoA)]];
$work = $store->publicBySlug($hex(), 'sweater-1');
$check('public page: private entry text is not in the snapshot', $work !== null && $work['snapshot']['updates'] === []);
$check('public page: private photo is not in the snapshot', $work !== null && $work['snapshot']['photoIds'] === [$photoB, $photoC] && $work['coverPhotoId'] === $photoB);

// --- P2: guest photo needs the gallery switched on and the work's own channel --------------------
$owner = $hex();
$channel = $hex();
$photoRow = static fn (array $over = []): array => $over + [
    'file_name' => str_repeat('a', 32) . '.jpg', 'alt' => '',
    'customer_id' => hex2bin($owner), 'sales_channel_id' => hex2bin($channel), 'hidden_at' => null,
];
$run = static function (?string $customer, string $inChannel, bool $gallery) use ($photoRow, $hex): ?array {
    $db = new Connection();
    $id = $hex();
    $db->assoc = [$photoRow(['published_revision' => json_encode(['photoIds' => [$id]])])];

    return (new ProjectStore($db))->photoFile($id, $customer, $inChannel, $gallery);
};
$check('photo: guest, gallery on, own channel -> served', $run(null, $channel, true) !== null);
$check('photo: guest, gallery off -> 404', $run(null, $channel, false) === null);
$check('photo: guest, another channel -> 404', $run(null, $hex(), true) === null);
$check('photo: owner keeps the preview with the gallery off', ($run($owner, $channel, false)['public'] ?? null) === false);
$check('photo: owner keeps the preview in another channel', $run($owner, $hex(), true) !== null);

if ($failures !== []) {
    fwrite(STDERR, 'FAILED: ' . implode(', ', $failures) . "\n");
    exit(1);
}
echo "ok\n";
