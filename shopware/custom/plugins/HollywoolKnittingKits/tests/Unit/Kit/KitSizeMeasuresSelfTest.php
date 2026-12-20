<?php declare(strict_types=1);

/**
 * Kit size measures (Resources/kit-measurements/<key>.json): the committed files carry the
 * pattern tables (Aki 42-44 = body chest 80-88 cm, finished width laid flat 53-55 cm), and the
 * live size label matches its row by the leading size token, tolerating the body-chest
 * parenthesis ("42–44 (80–88 cm)", "S (EU 42–44, 82–88 cm)") and en-dash vs hyphen.
 */

use Hollywool\KnittingKits\Kit\KitMeasurements;
use Hollywool\KnittingKits\Kit\KitPresentation;

$root = dirname(__DIR__, 3);
$failures = [];
$check = static function (bool $cond, string $msg) use (&$failures): void {
    if (!$cond) {
        $failures[] = $msg;
        fwrite(STDERR, "ПРОВАЛ: $msg\n");
    }
};

spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'Hollywool\\KnittingKits\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = $root . '/src/' . str_replace('\\', '/', substr($class, \strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

// The committed files: body chest and finished width per size, from the pattern tables.
$library = new KitMeasurements();
$aki = $library->sizes('aki');
$check(\is_array($aki) && \count($aki) === 4, 'aki has a row per size');
$check($aki !== null && $aki[0] === ['label' => '42-44', 'body' => [80, 88], 'width' => [53, 55]], 'aki 42-44: body 80-88, width 53-55');
$colette = $library->sizes('colette-cardigan');
$check(\is_array($colette) && \count($colette) === 6, 'colette has a row per size');
$coletteS = null;
foreach (\is_array($colette) ? $colette : [] as $row) {
    if ($row['label'] === 'S') {
        $coletteS = $row;
    }
}
$check($coletteS === ['label' => 'S', 'body' => [82, 88], 'width' => [54, 57]], 'colette S: body 82-88, width 54-57');
$check($library->sizes('anatomy-socks') === null, 'kit without the file gets no measures');
$check($library->sizes(null) === null, 'no key, no measures');
$check($library->sizes('../aki') === null, 'a path is not a key');

// A broken or partial file yields only its sane rows, never a wrong measure.
$tmp = sys_get_temp_dir() . '/hw-measures-' . bin2hex(random_bytes(4));
mkdir($tmp);
file_put_contents($tmp . '/demo.json', (string) json_encode([
    'sizes' => [
        ['label' => 'S', 'body' => [82, 88], 'width' => 54],
        ['label' => 'M', 'body' => [90], 'width' => [60, 64]],
        ['label' => 'L', 'body' => 'x', 'width' => [65, 70]],
        ['label' => '', 'body' => [100, 108], 'width' => [73, 77]],
        'not a row',
    ],
]));
$demo = (new KitMeasurements($tmp))->sizes('demo');
$check($demo === [
    ['label' => 'S', 'body' => [82, 88], 'width' => [54, 54]],
    ['label' => 'M', 'body' => [90, 90], 'width' => [60, 64]],
], 'single numbers become pairs, garbage rows are dropped');
file_put_contents($tmp . '/broken.json', '{not json');
$check((new KitMeasurements($tmp))->sizes('broken') === null, 'a file that is not json is refused');
$check((new KitMeasurements($tmp))->sizes('missing') === null, 'missing file in a given directory');
unlink($tmp . '/demo.json');
unlink($tmp . '/broken.json');
rmdir($tmp);

// The live label may carry a parenthesis with the chest: match on the leading size token.
$check(KitPresentation::measuresForSize(\is_array($aki) ? $aki : [], '42–44 (80–88 cm)') === ['body' => [80, 88], 'width' => [53, 55]], 'parenthesis label matches the row');
$check(KitPresentation::measuresForSize(\is_array($aki) ? $aki : [], '42-44') === ['body' => [80, 88], 'width' => [53, 55]], 'hyphen matches the row dash');
$check(KitPresentation::measuresForSize(\is_array($aki) ? $aki : [], '54–56 (105–112 cm)') === ['body' => [105, 112], 'width' => [65, 67]], 'the largest size matches its own row');
$check(KitPresentation::measuresForSize(\is_array($colette) ? $colette : [], 'S (EU 42–44, 82–88 cm)') === ['body' => [82, 88], 'width' => [54, 57]], 'letter size with EU parenthesis matches');
$check(KitPresentation::measuresForSize(\is_array($aki) ? $aki : [], '60-62') === null, 'unknown size gets no measures');
$check(KitPresentation::measuresForSize(\is_array($aki) ? $aki : [], '') === null, 'empty label gets no measures');
$check(KitPresentation::measuresForSize([['label' => 'S', 'body' => [82, 88]]], 'S') === null, 'a row without width is not a measure');

if ($failures !== []) {
    exit(1);
}
echo "OK KitSizeMeasures\n";
