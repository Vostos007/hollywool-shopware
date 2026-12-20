<?php declare(strict_types=1);

/** Garment schematics: lookup by key and by PDF product number, language fallback, bad keys. */

use Hollywool\KnittingKits\Kit\SchematicLibrary;

$root = dirname(__DIR__, 3);
require $root . '/src/Kit/SchematicLibrary.php';
$failures = 0;
$check = static function (bool $cond, string $msg) use (&$failures): void {
    if (!$cond) {
        ++$failures;
        fwrite(STDERR, "ПРОВАЛ: $msg\n");
    }
};

$dir = sys_get_temp_dir() . '/hw-schematics-' . bin2hex(random_bytes(4));
mkdir($dir);
file_put_contents($dir . '/index.json', json_encode(['products' => ['HW-PATTERN-a' => 'alpha', 'HW-PATTERN-missing' => 'missing']]));
file_put_contents($dir . '/alpha.en.svg', '<svg class="hws">en</svg>');
file_put_contents($dir . '/alpha.ru.svg', '<svg class="hws">ru</svg>');
file_put_contents($dir . '/beta.en.svg', '<svg class="hws">beta</svg>');
file_put_contents($dir . '/gamma.en.svg', 'not an svg');
file_put_contents($dir . '/delta.fr.svg', '<svg class="hws">delta</svg>');
file_put_contents($dir . '/invalid_key.en.svg', '<svg class="hws">underscored key</svg>');
file_put_contents($dir . '/long-language.eng.svg', '<svg class="hws">wrong suffix</svg>');
file_put_contents($dir . '/not-a-diagram.en.txt', '<svg class="hws">wrong extension</svg>');
file_put_contents($dir . '/alpha.sketch.svg', '<svg data-sketch="x">garment</svg>');
$lib = new SchematicLibrary($dir);

$check($lib->keyForProductNumber('HW-PATTERN-a') === 'alpha', 'number maps to key');
$check($lib->keyForProductNumber('HW-PATTERN-x') === null, 'unknown number: no key');
$check($lib->keyForProductNumber(null) === null, 'no number: no key');
$check(($lib->find('alpha', 'ru-RU')['svg'] ?? '') === '<svg class="hws">ru</svg>', 'page language first');
$check(($lib->find('beta', 'de-DE')['language'] ?? '') === 'en', 'English when the language has no file');
$check($lib->find('beta', 'de-DE')['file'] === 'beta.en.svg', 'file name');
$check($lib->find('gamma', 'en-GB') === null, 'a file that is not an SVG is not inlined');
$check($lib->find('missing', 'en-GB') === null, 'no file, no schematic');
$check($lib->find('../alpha', 'en-GB') === null, 'path in key is refused');
$check($lib->find(null, 'en-GB') === null, 'no key');
$check($lib->sketch('alpha') === '<svg data-sketch="x">garment</svg>', 'garment sketch by key');
$check($lib->sketch('beta') === null, 'no sketch file, no sketch (the schematic stays)');
$check($lib->sketch('../alpha') === null && $lib->sketch(null) === null, 'bad key: no sketch');
$check($lib->availableKeys() === ['alpha', 'beta', 'delta'], 'inventory lists valid unique SVG stems independently of the PDF index');
$check($lib->keyForProductNumber('HW-PATTERN-missing') === 'missing', 'the PDF mapping is independent of diagram availability');

$real = new SchematicLibrary();
$check(($real->find('semiprecious', 'ru-RU')['language'] ?? '') === 'ru', 'shipped semiprecious.ru.svg is found');
$check($real->keyForProductNumber('HW-PATTERN-semiprecious-sweater') === 'semiprecious', 'shipped index.json maps the live number');
$check(str_contains($real->sketch('aki') ?? '', 'data-sketch'), 'shipped aki.sketch.svg is found');
$check(in_array('anatomy-socks', $real->availableKeys(), true), 'the preview includes a shipped diagram without a PDF mapping');

array_map('unlink', glob($dir . '/*'));
rmdir($dir);
exit($failures === 0 ? 0 : 1);
