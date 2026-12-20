<?php declare(strict_types=1);

/**
 * Kit page presentation (V109): content is normalised, and a preset or default shade becomes a
 * variant id only when the recipe offers it and stock covers the role. All or nothing.
 */

use Hollywool\KnittingKits\Kit\KitPresentation;

$root = dirname(__DIR__, 3);
$failures = [];

function check(bool $cond, string $msg): void
{
    global $failures;
    if (!$cond) {
        $failures[] = $msg;
        fwrite(STDERR, "ПРОВАЛ: $msg\n");
    }
}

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

$options = ['main' => ['id-01', 'id-05'], 'contrast' => ['id-13']];
$ids = ['N-01' => 'id-01', 'N-05' => 'id-05', 'N-13' => 'id-13', 'N-99' => 'id-99'];
$stock = ['id-01' => 5, 'id-05' => 2, 'id-13' => 1, 'id-99' => 50];
$qty = ['main' => 5, 'contrast' => 1];

check(KitPresentation::resolve(['main' => 'N-01', 'contrast' => 'N-13'], $options, $ids, $stock, $qty) === ['main' => 'id-01', 'contrast' => 'id-13'], 'happy pair');
check(KitPresentation::resolve(['main' => 'N-404'], $options, $ids, $stock, $qty) === null, 'stale product number');
check(KitPresentation::resolve(['main' => 'N-99'], $options, $ids, $stock, $qty) === null, 'role does not offer the variant');
check(KitPresentation::resolve(['main' => 'N-05'], $options, $ids, $stock, $qty) === null, 'stock short of the role quantity');
check(KitPresentation::resolve(['main' => 'N-01', 'contrast' => 'N-05'], $options, $ids, $stock, $qty) === null, 'one bad shade voids the pair');
check(KitPresentation::resolve(['nope' => 'N-01'], $options, $ids, $stock, $qty) === null, 'unknown role');
check(KitPresentation::resolve([], $options, $ids, $stock, $qty) === null, 'empty pair');

$empty = KitPresentation::fromCustomFields(null);
check($empty['facts'] === '' && $empty['presets'] === [] && $empty['defaults'] === [] && $empty['tryOn'] === null, 'no field gives an empty presentation');

$tryOn = ['textile' => 'kit/a.png', 'yoke' => 'kit/b.png', 'frame' => ['x' => 1, 'y' => 2, 'w' => 3, 'h' => 4], 'design' => ['x' => 0, 'y' => 0, 'w' => 5, 'h' => 6], 'yokePath' => 'M0 0L1 1Z'];
$p = KitPresentation::fromCustomFields([KitPresentation::CUSTOM_FIELD => json_encode([
    'crumb' => ' Short ',
    'sizes' => ['42' => ['girth' => 98], '44' => 'x', '46' => ['girth' => 999]],
    'presets' => [['label' => 'A', 'roles' => ['main' => 'N-01']], ['label' => '', 'roles' => ['main' => 'N-01']], ['label' => 'B', 'roles' => ['Bad Role' => 'N-01']]],
    'defaults' => ['main' => 'N-01', 'x y' => 'N-02'],
    'tryOn' => $tryOn,
])]);
check($p['crumb'] === 'Short', 'text is trimmed');
check($p['sizes'] === ['42' => ['girth' => 98]], 'only sane girths survive');
check($p['presets'] === [['label' => 'A', 'roles' => ['main' => 'N-01']]], 'presets without label or valid roles are dropped');
check($p['defaults'] === ['main' => 'N-01'], 'role keys are validated');
check($p['tryOn'] === $tryOn, 'valid try-on is kept');
$z = KitPresentation::fromCustomFields([KitPresentation::CUSTOM_FIELD => ['tryOn' => $tryOn + ['zones' => 'kit/zones.json']]]);
check(($z['tryOn']['zones'] ?? null) === 'kit/zones.json', 'try-on zones file is kept');
foreach (['../zones.json', 'kit/zones.js', 'kit/../a.json', 42] as $badZones) {
    $q = KitPresentation::fromCustomFields([KitPresentation::CUSTOM_FIELD => ['tryOn' => $tryOn + ['zones' => $badZones]]]);
    check($q['tryOn'] === $tryOn, 'malformed zones file is dropped, try-on stays: ' . var_export($badZones, true));
}

foreach ([
    'path traversal' => ['textile' => '../etc/passwd'],
    'script in path' => ['yokePath' => 'M0 0"><script>'],
    'zero size' => ['frame' => ['x' => 0, 'y' => 0, 'w' => 0, 'h' => 4]],
    'missing rect key' => ['design' => ['x' => 0, 'y' => 0, 'w' => 5]],
] as $name => $bad) {
    $q = KitPresentation::fromCustomFields([KitPresentation::CUSTOM_FIELD => ['tryOn' => array_replace($tryOn, $bad)]]);
    check($q['tryOn'] === null, "garbage try-on gives null: $name");
}

// Round A: shortPatternName strips PDF/pattern suffixes in ru/en/de/fr and prefers explicit crumb.
check(KitPresentation::shortPatternName('Свитер Semiprecious — описание вязания спицами (PDF)') === 'Свитер Semiprecious', 'ru PDF suffix stripped');
check(KitPresentation::shortPatternName('Semiprecious Sweater — Knitting Pattern (PDF)') === 'Semiprecious Sweater', 'en PDF suffix stripped');
check(KitPresentation::shortPatternName('Semiprecious Pullover – Strickanleitung (PDF)') === 'Semiprecious Pullover', 'de PDF suffix stripped');
check(KitPresentation::shortPatternName('Pull Semiprecious — modèle de tricot (PDF)') === 'Pull Semiprecious', 'fr PDF suffix stripped');
check(KitPresentation::shortPatternName('Свитер Semiprecious — описание (PDF)', 'Semiprecious') === 'Semiprecious', 'explicit crumb wins');
check(KitPresentation::shortPatternName('Semiprecious Sweater (PDF)') === 'Semiprecious Sweater', 'trailing (PDF) stripped');
// A hyphen inside a word is not the separator, and trimming must not cut a multibyte letter (Snowberry, 10.12).
check(KitPresentation::shortPatternName('Свитер-лопапейса Snowberry — описание вязания спицами (PDF, на английском)') === 'Свитер-лопапейса Snowberry', 'intra-word hyphen kept, ru');
check(KitPresentation::shortPatternName('Lopapeysa Pullover Snowberry – Strickanleitung (PDF, Englisch)') === 'Lopapeysa Pullover Snowberry', 'de en-dash separator');
check(KitPresentation::shortPatternName('Свитер') === 'Свитер', 'trailing Cyrillic letter not cut by trim');
check(KitPresentation::shortPatternName('Шапка Leon-and-Matilda - схема (PDF)') === 'Шапка Leon-and-Matilda', 'spaced ASCII hyphen still separates');
check(KitPresentation::shortPatternName('Mütze- Strickanleitung (PDF)') === 'Mütze', 'hyphen with one-side space still separates');

// Round A: girthForSize tolerates ASCII hyphen vs en-dash, and sizes_json fallback works.
$girths = ['42–44' => ['girth' => 98], '46–48' => ['girth' => 104]];
check(KitPresentation::girthForSize($girths, '42–44') === 98, 'exact girth match');
check(KitPresentation::girthForSize($girths, '42-44') === 98, 'hyphen matches en-dash');
check(KitPresentation::girthForSize($girths, '50-52') === null, 'missing size returns null');

$fromSizesJson = KitPresentation::fromCustomFields([
    KitPresentation::CUSTOM_FIELD => ['title' => ' Набор для вязания свитера Semiprecious ', 'sizes' => ['42–44' => ['girth' => 98]]],
    'hollywool_kit_sizes_json' => json_encode([
        ['size_label' => '42–44', 'girth' => 100],
        ['size_label' => '46–48', 'body_width' => 52],
        ['size_label' => '50–52', 'girth_cm' => 110],
    ]),
]);
check($fromSizesJson['title'] === 'Набор для вязания свитера Semiprecious', 'optional title is trimmed');
check($fromSizesJson['sizes']['42–44']['girth'] === 98, 'presentation girth wins over sizes_json');
check($fromSizesJson['sizes']['46–48']['girth'] === 104, 'body_width * 2 fallback');
check($fromSizesJson['sizes']['50–52']['girth'] === 110, 'girth_cm fallback');
// Disk fallback for bundled kit-fit/<patternKey>/zones.json (e.g. semiprecious)
$kitFitDir = $root . '/src/Resources/public/kit-fit';
$disk = KitPresentation::tryOnFromDisk('semiprecious', $kitFitDir);
check($disk !== null, 'semiprecious tryOn loads from bundled kit-fit');
check(($disk['zones'] ?? null) === 'semiprecious/zones.json', 'disk tryOn carries zones.json');
check(($disk['textile'] ?? null) === 'semiprecious/textile.png', 'disk tryOn carries textile.png');
check(($disk['yoke'] ?? null) === 'semiprecious/yoke.png', 'disk tryOn carries yoke.png');
check(($disk['frame']['w'] ?? 0) === 348 && ($disk['frame']['h'] ?? 0) === 395, 'disk tryOn frame matches zones.json dimensions');
check(!isset($disk['ownPhoto']), 'semiprecious close-up is not a gallery cut-out: keeps its drawn sketch');
$own = KitPresentation::tryOnFromDisk('anatomy-socks', $kitFitDir);
check(($own['ownPhoto'] ?? false) === true && ($own['galleryPosition'] ?? 0) === 7, 'anatomy-socks cut-out names its gallery photo');
$stray = sys_get_temp_dir() . '/hwk-fit-' . bin2hex(random_bytes(4));
mkdir($stray . '/demo', 0777, true);
copy($kitFitDir . '/semiprecious/zones.json', $stray . '/demo/zones.json');
foreach (['textile.png', 'yoke.png'] as $f) {
    copy($kitFitDir . '/semiprecious/' . $f, $stray . '/demo/' . $f);
}
file_put_contents($stray . '/demo/textile.webp', 'stale');
check((KitPresentation::tryOnFromDisk('demo', $stray)['textile'] ?? null) === 'demo/textile.png', 'the photo zones.json names wins over a stray textile.webp');
array_map('unlink', glob($stray . '/demo/*'));
rmdir($stray . '/demo');
rmdir($stray);
check(KitPresentation::tryOnFromDisk('../semiprecious', $kitFitDir) === null, 'path traversal patternKey is rejected');
check(KitPresentation::tryOnFromDisk('no-such-kit', $kitFitDir) === null, 'missing kit-fit directory returns null');

// Auto-generated ready colour pairs from real selectable yarn options
$yarnOpts = [
    ['id' => 'v-dark', 'label' => 'Chocolate', 'lightness' => 0.35],
    ['id' => 'v-mid', 'label' => 'Slate Blue', 'lightness' => 0.55],
    ['id' => 'v-light', 'label' => 'Natural', 'lightness' => 0.85],
    ['id' => 'v-rose', 'label' => 'Dusty Rose', 'lightness' => 0.68],
];
$auto = KitPresentation::autoPresets([
    ['key' => 'main', 'options' => $yarnOpts],
    ['key' => 'contrast', 'options' => $yarnOpts],
], 3);
check(\count($auto) === 3, 'autoPresets returns 3 ready colour pairs');
check($auto[0]['roles'] === ['main' => 'v-light', 'contrast' => 'v-dark'], 'first pair is highest contrast (light + dark)');
check($auto[0]['label'] === 'Natural + Chocolate', 'preset label uses real translated shade names');
$sigs = [];
foreach ($auto as $pair) {
    check($pair['roles']['main'] !== $pair['roles']['contrast'], 'auto pair uses two distinct shades');
    $sig = $pair['roles']['main'] . '|' . $pair['roles']['contrast'];
    check(!isset($sigs[$sig]), 'auto pairs are unique');
    $sigs[$sig] = true;
}
check(KitPresentation::autoPresets([['key' => 'main', 'options' => $yarnOpts]], 3) === [], 'single yarn role yields no pairs');
check(KitPresentation::autoPresets([
    ['key' => 'main', 'options' => [['id' => 'v-only', 'label' => 'Only', 'lightness' => 0.5]]],
    ['key' => 'contrast', 'options' => [['id' => 'v-only', 'label' => 'Only', 'lightness' => 0.5]]],
], 3) === [], 'same single shade in both roles yields no pair');
check(KitPresentation::autoPresets([
    ['key' => 'main', 'options' => []],
    ['key' => 'contrast', 'options' => $yarnOpts],
], 3) === [], 'empty selectable options for a role yields no pairs');

// shadeHex: own colour code first, else the measured OKLab, same maths as kit-media.js.
check(KitPresentation::shadeHex('#A1B2C3', [0.5, 0.0, 0.0]) === '#a1b2c3', 'own colour code wins');
check(KitPresentation::shadeHex(null, [1.0, 0.0, 0.0]) === '#ffffff', 'oklab white');
check(KitPresentation::shadeHex(null, [0.0, 0.0, 0.0]) === '#000000', 'oklab black');
check(KitPresentation::shadeHex(null, [0.627955, 0.224863, 0.125846]) === '#ff0000', 'oklab sRGB red');
check(KitPresentation::shadeHex(null, [0.6, 0.4, 0.0]) === '#e6007a', 'out-of-gamut colour lands on the gamut (same as kit-media.js)');
check(KitPresentation::shadeHex(null, ['a' => 0.14, 'b' => 0.04, 'L' => 0.45]) === null, 'keyed oklab refused');
check(KitPresentation::shadeHex(null, [1 => 0.45, 2 => 0.1, 3 => 0.0]) === null, 'sparse oklab refused');
check(KitPresentation::shadeHex("#A1B2C3\n", null) === null, 'colour code with a trailing newline refused');
foreach ([null, 'x', [0.5, 0.1], [0.5, 'a', 0.1], [1.5, 0.0, 0.0], [0.5, NAN, 0.0], ['L' => 0.5]] as $bad) {
    check(KitPresentation::shadeHex(null, $bad) === null, 'bad oklab gives no colour: ' . json_encode($bad, JSON_PARTIAL_OUTPUT_ON_ERROR));
}
check(KitPresentation::shadeHex('#12345', null) === null, 'short colour code ignored');

if ($failures !== []) {
    exit(1);
}
echo "OK KitPresentation\n";
