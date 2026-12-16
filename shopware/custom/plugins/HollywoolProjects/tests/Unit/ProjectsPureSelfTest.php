<?php declare(strict_types=1);

// Pure-PHP self-test of the rules that keep private material private (wave 8). No Shopware
// autoload needed: the three classes under test have no framework dependencies.
require_once __DIR__ . '/../../src/Service/ProjectText.php';
require_once __DIR__ . '/../../src/Service/ProjectSnapshot.php';
require_once __DIR__ . '/../../src/Service/WorksCacheInvalidator.php';
require_once __DIR__ . '/../../src/Service/RestockAnalogs.php';

use Hollywool\Projects\Service\ProjectSnapshot;
use Hollywool\Projects\Service\RestockAnalogs;
use Hollywool\Projects\Service\ProjectText;
use Hollywool\Projects\Service\WorksCacheInvalidator;

$failures = [];
$check = static function (string $name, bool $ok) use (&$failures): void {
    if (!$ok) {
        $failures[] = $name;
    }
};

// Text: tags and control characters go, length is cut, stage names are a closed list.
$check('strip tags', ProjectText::clean('<script>alert(1)</script>Hi <b>there</b>', 100) === 'alert(1)Hi there');
$check('control chars', ProjectText::clean("a\x00b\x07c", 100) === 'abc');
$check('cut length', mb_strlen(ProjectText::clean(str_repeat('я', 500), 40)) === 40);
$check('line folds spaces', ProjectText::line("a \n  b", 40) === 'a b');
$check('stage whitelist', ProjectText::stage('start') === 'start' && ProjectText::stage('x') === null && ProjectText::stage(['start']) === null);
$check('progress whitelist', ProjectText::progress('done') === 'done' && ProjectText::progress('published') === null);
$check('slug cyrillic and latin', ProjectText::slug('Свитер Sweater №1', 'abcdef0123456789') === 'sviter-sweater-1-abcdef01');
$check('slug german', ProjectText::slug('Größe Mütze', 'abcdef0123456789') === 'groesse-muetze-abcdef01');
$check('slug empty stem', ProjectText::slug('!!!', 'abcdef0123456789') === 'work-abcdef01');

// Snapshot: only what the author marked public leaves the draft.
$project = ['title' => 'Sweater', 'progress_state' => 'done', 'pattern_product_id' => 'aa'];
$updates = [
    ['id' => 'u1', 'stage' => 'start', 'body' => 'public note', 'is_public' => 1, 'created_at' => '2026-12-01 10:00:00'],
    ['id' => 'u2', 'stage' => null, 'body' => 'private note', 'is_public' => 0, 'created_at' => '2026-12-02 10:00:00'],
];
$photos = [
    ['id' => 'p1', 'update_id' => null, 'alt' => 'front', 'width' => 800, 'height' => 600, 'is_public' => 1],
    ['id' => 'p2', 'update_id' => 'u2', 'alt' => '', 'width' => 1, 'height' => 1, 'is_public' => 1], // flagged, but its entry is private
    ['id' => 'p3', 'update_id' => 'u1', 'alt' => '', 'width' => 1, 'height' => 1, 'is_public' => 0], // entry public, photo private
    ['id' => 'p4', 'update_id' => 'u1', 'alt' => '', 'width' => 400, 'height' => 500, 'is_public' => 1],
];
$materials = [['product_id' => 'bb', 'custom_label' => null, 'quantity' => 5, 'unit' => 'balls']];
$snap = ProjectSnapshot::build($project, 'Anna K', $updates, $photos, $materials);
$json = json_encode($snap, JSON_THROW_ON_ERROR);

$check('private note absent', !str_contains($json, 'private note'));
$check('public note present', str_contains($json, 'public note'));
$check('photo of private entry absent', !\in_array('p2', $snap['photoIds'], true));
$check('private photo of public entry absent', !\in_array('p3', $snap['photoIds'], true));
$check('public photos present in order', $snap['photoIds'] === ['p1', 'p4']);
$check('dimensions kept', $snap['photos'][0]['width'] === 800 && $snap['photos'][0]['height'] === 600);
$check('product ids in json for the product block', str_contains($json, '"productId":"bb"') && str_contains($json, '"patternProductId":"aa"'));
$check('ready', ProjectSnapshot::readiness($snap) === null);
$check('score counts materials and notes', ProjectSnapshot::score($snap) === 2 + 1 + 2);

// Admission: no photo, no author name, nothing to say -> not ready.
$noPhoto = ProjectSnapshot::build($project, 'Anna K', $updates, [['id' => 'p9', 'update_id' => null, 'alt' => '', 'is_public' => 0]], $materials);
$check('needs a public photo', ProjectSnapshot::readiness($noPhoto) === 'photo');
$noName = ProjectSnapshot::build($project, '', $updates, $photos, $materials);
$check('needs an author name', ProjectSnapshot::readiness($noName) === 'pseudonym');
$bare = ProjectSnapshot::build($project, 'Anna K', [['id' => 'u2', 'stage' => null, 'body' => 'x', 'is_public' => 0, 'created_at' => '2026-12-02 10:00:00']], $photos, []);
$check('needs material or public note', ProjectSnapshot::readiness($bare) === 'content');
$noTitle = ProjectSnapshot::build(['title' => ' ', 'progress_state' => 'done', 'pattern_product_id' => null], 'A', $updates, $photos, $materials);
$check('needs a title', ProjectSnapshot::readiness($noTitle) === 'title');

// Cache: a change to a work refreshes the pages of its pattern and its materials, nothing invalid.
$a = bin2hex(random_bytes(16));
$b = bin2hex(random_bytes(16));
$ids = WorksCacheInvalidator::productIds(['patternProductId' => $a, 'materials' => [['productId' => $b], ['productId' => $a], ['productId' => 'not-a-uuid'], ['productId' => null]]]);
$check('cache product ids unique and valid', $ids === [$a, $b]);

// Analogues of a sold-out product: matcher order, only what is in stock, at most three.
$item = static fn (?int $available, int $stock) => new class($available, $stock) {
    public function __construct(private ?int $available, private int $stock)
    {
    }

    public function getAvailableStock(): ?int
    {
        return $this->available;
    }

    public function getStock(): int
    {
        return $this->stock;
    }
};
$byId = ['a' => $item(0, 9), 'b' => $item(4, 0), 'c' => $item(null, 2), 'd' => $item(7, 7), 'e' => $item(1, 1)];
$picked = RestockAnalogs::pick(['a', 'b', 'gone', 'c', 'd', 'e'], $byId);
$check('analogs: out of stock and unknown ids are dropped, order kept, three at most', $picked === [$byId['b'], $byId['c'], $byId['d']]);
// Parent with no stock of its own whose colour is in stock (the matcher's family rule): shown only when named sellable.
$check('analogs: parent at 0 is replaced by its sellable variant', RestockAnalogs::pick(['a'], $byId, 3, ['a' => $byId['e']]) === [$byId['e']]);
$check('analogs: parent at 0 without a sellable variant stays out', RestockAnalogs::pick(['a'], $byId, 3, ['b' => $byId['e']]) === []);
$check('analogs: sellable-family hint never revives an unknown id', RestockAnalogs::pick(['gone'], $byId, 3, ['gone' => $byId['e']]) === []);
$check('analogs: nothing left -> empty list', RestockAnalogs::pick(['a'], $byId) === []);
$check('analogs: available stock wins over the raw stock', RestockAnalogs::stock($byId['a']) === 0 && RestockAnalogs::stock($byId['c']) === 2);

// Revoking: the entry, its photos and the named photos leave the copy; the rest stays.
$full = ProjectSnapshot::build($project, 'Anna K', $updates, $photos, $materials);
$cut = ProjectSnapshot::withoutPrivate($full, ['u1'], ['p1']);
$check('without private: entry gone', $cut['updates'] === []);
$check('without private: named photo and the entry photos gone', $cut['photoIds'] === [] && $cut['photos'] === []);
$check('without private: materials stay, input untouched', \count($cut['materials']) === 1 && $full['photoIds'] === ['p1', 'p4']);

if ($failures !== []) {
    fwrite(STDERR, 'FAILED: ' . implode(', ', $failures) . "\n");
    exit(1);
}
echo "ok\n";
