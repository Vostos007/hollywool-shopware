<?php declare(strict_types=1);

/** Drawn kit sketches: one file per pattern key, any page language, bad keys and non-SVG refused. */

use Hollywool\KnittingKits\Kit\KitSketchLibrary;

$root = dirname(__DIR__, 3);
require $root . '/src/Kit/SchematicLibrary.php';
require $root . '/src/Kit/KitSketchLibrary.php';
$failures = 0;
$check = static function (bool $cond, string $msg) use (&$failures): void {
    if (!$cond) {
        ++$failures;
        fwrite(STDERR, "ПРОВАЛ: $msg\n");
    }
};

$dir = sys_get_temp_dir() . '/hw-sketches-' . bin2hex(random_bytes(4));
mkdir($dir);
file_put_contents($dir . '/alpha.en.svg', '<svg class="hws">alpha</svg>');
file_put_contents($dir . '/beta.en.svg', 'not an svg');
$lib = new KitSketchLibrary($dir);

$found = $lib->find('alpha');
$check($found !== null && $found['svg'] === '<svg class="hws">alpha</svg>', 'sketch found by pattern key');
$check($lib->find('beta') === null, 'a file that is not an svg is refused');
$check($lib->find('missing') === null, 'no file, no sketch');
$check($lib->find(null) === null, 'no key, no sketch');
$check($lib->find('../alpha') === null, 'a path is not a key');
$check((new KitSketchLibrary())->find('no-such-kit-xyz') === null, 'default directory resolves without error');

array_map('unlink', glob($dir . '/*'));
rmdir($dir);
if ($failures > 0) {
    exit(1);
}
echo "OK\n";
