<?php declare(strict_types=1);

/**
 * Pure self-test for the locale-aware visual classification of variant
 * groups — the decisive rule of the PDP photo-swatch fix (leaf 1.2.1,
 * 2026-08-25): a visual axis must stay visual under its live translated
 * group names in BOTH classification layers, while technical groups stay
 * text and colour-only wording is untouched.
 *
 * Census evidence: 2,699 of 4,916 active parents rendered text options in
 * DE/RU because 'Produktoption' and 'Вариант товара' matched neither the
 * PHP GROUP_VISUAL list nor the main.js visual regexes; live probe also
 * proved 'Option du produit' fails the PHP list (FR endpoint 0/569 images
 * vs 569/569 on EN), so it is covered here as well.
 *
 * The JavaScript layer is tested through the REAL regex literals extracted
 * from main.js, so a regression back to ASCII \b boundaries for the
 * Cyrillic phrase fails here even though PHP would still pass.
 *
 * Run: php tests/Unit/Storefront/ProductCardVariantPresenterPureSelfTest.php
 *      php tests/Unit/Storefront/ProductCardVariantPresenterPureSelfTest.php --all
 * (--all reports every failure instead of stopping at the first.)
 */

function check(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    if (!in_array('--all', $_SERVER['argv'] ?? [], true)) {
        fwrite(STDERR, "ПРОВАЛ: $message\n");
        exit(1);
    }
    $GLOBALS['failures'][] = $message;
}

function report(): void
{
    if (empty($GLOBALS['failures'])) {
        return;
    }
    foreach ($GLOBALS['failures'] as $message) {
        fwrite(STDERR, "ПРОВАЛ: $message\n");
    }
    exit(1);
}

require dirname(__DIR__, 3) . '/src/Storefront/ProductCard/ProductCardVariantPresenter.php';

use Hollywool\Perf\Storefront\ProductCard\ProductCardVariantPresenter;

$presenter = new ProductCardVariantPresenter();

// --- PHP layer: the live translated visual names must classify as visual ---
check($presenter->isVisualOptionGroup('Produktoption'), 'PHP: Produktoption (DE) must be a visual group');
check($presenter->isVisualOptionGroup('Вариант товара'), 'PHP: Вариант товара (RU) must be a visual group');
check($presenter->isVisualOptionGroup('Option du produit'), 'PHP: Option du produit (FR) must be a visual group');
// EN names that already worked stay visual
check($presenter->isVisualOptionGroup('Product option'), 'PHP: Product option (EN) must stay visual');
check($presenter->isVisualOptionGroup('Color'), 'PHP: Color (EN) must stay visual');
check($presenter->isVisualOptionGroup('Farbe'), 'PHP: Farbe (DE) must stay visual');

// --- PHP layer: technical groups stay text in every locale ---
foreach (['Needle size / length', 'Nadelstärke / Länge', 'Sprache', 'Größe', 'Length', 'Материал'] as $technical) {
    check(!$presenter->isVisualOptionGroup($technical), "PHP: technical group {$technical} must stay text");
}

// --- PHP layer: colour-only wording is untouched ---
check(!$presenter->isColourOptionGroup('Produktoption', false), 'PHP: Produktoption is not a colour group');
check(!$presenter->isColourOptionGroup('Вариант товара', false), 'PHP: Вариант товара is not a colour group');
check($presenter->isColourOptionGroup('Farbe', false), 'PHP: Farbe stays a colour group');

// --- PHP layer: visualChildOption resolves the translated visual axis ---
$produktOptionChild = new Leaf121FakeProduct([
    new Leaf121FakeOption('58b8a70c9e12501c8f6ceaae2295657a', '00105 natural', 'Produktoption'),
]);
$visual = $presenter->visualChildOption($produktOptionChild);
check(($visual['optionId'] ?? '') === '58b8a70c9e12501c8f6ceaae2295657a', 'PHP: visualChildOption resolves a Produktoption child');
check(($visual['label'] ?? '') === '00105 natural', 'PHP: visualChildOption returns the option label');

$variantTovarChild = new Leaf121FakeProduct([
    new Leaf121FakeOption('777888999000111222333444555666777', '00105 натуральный', 'Вариант товара'),
]);
$visual = $presenter->visualChildOption($variantTovarChild);
check(($visual['optionId'] ?? '') === '777888999000111222333444555666777', 'PHP: visualChildOption resolves a Вариант товара child');

$needleChild = new Leaf121FakeProduct([
    new Leaf121FakeOption('888999000111222333444555666777888', '4,00 mm / 100 cm', 'Needle size / length'),
]);
check($presenter->visualChildOption($needleChild) === [], 'PHP: a technical-only child stays non-visual');

// --- JavaScript layer: the REAL regexes from main.js must match the live titles ---
$mainJs = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Resources/app/storefront/src/main.js');

function leaf121_extract_js_regex(string $source, string $functionName): string
{
    $found = preg_match(
        '/function\s+' . $functionName . '\s*\([^)]*\)\s*\{([^}]*)return\s+(\/[^\/\n]+\/[a-z]*)\s*\.test\(/',
        $source,
        $matches,
    );
    check($found === 1, "JS: regex literal of {$functionName} not found in main.js");
    return $matches[2];
}

function leaf121_js_matches(string $literal, string $title): bool
{
    $lastSlash = (int) strrpos($literal, '/');
    $pattern = substr($literal, 1, $lastSlash - 1);
    $flags = substr($literal, $lastSlash + 1);
    check($flags === 'i', "JS: expected exactly the i flag, got {$flags}");

    $pcre = '~' . str_replace('~', '\~', $pattern) . '~';
    // JS /i = ASCII folding + Unicode simple folding. PCRE without /u only
    // does the ASCII half, and adding /u would turn \b Unicode-aware and
    // hide an ASCII-\b regression — so emulate the second half by also
    // matching the case-folded title case-sensitively (every non-ASCII
    // literal in these patterns is already lowercase).
    return preg_match($pcre . 'i', $title) === 1
        || preg_match($pcre, mb_strtolower($title, 'UTF-8')) === 1;
}

$jsVisual = leaf121_extract_js_regex($mainJs, 'isLargeVisualConfiguratorGroup');
$jsColour = leaf121_extract_js_regex($mainJs, 'isLargeColourConfiguratorGroup');

// live DOM titles (getLargeConfiguratorGroupName reads the rendered legend)
check(leaf121_js_matches($jsVisual, 'Produktoption auswählen'), 'JS: Produktoption auswählen must be visual');
// Cyrillic preceded by a Cyrillic word: an ASCII \b before вариант never
// matches there, so this assertion is the \b-independence proof
check(leaf121_js_matches($jsVisual, 'Выберите  Вариант товара'), 'JS: Выберите Вариант товара must be visual without ASCII word boundaries');
check(leaf121_js_matches($jsVisual, 'Sélectionnez Option du produit'), 'JS: Sélectionnez Option du produit must stay visual');
check(leaf121_js_matches($jsVisual, 'Select Product option'), 'JS: Select Product option must stay visual');
check(leaf121_js_matches($jsVisual, 'Select Shade'), 'JS: Select Shade must stay visual');

// technical titles never become visual
check(!leaf121_js_matches($jsVisual, 'Nadelstärke / Länge auswählen'), 'JS: Nadelstärke / Länge must stay text');
check(!leaf121_js_matches($jsVisual, 'Выберите Размер'), 'JS: Выберите Размер must stay text');
check(!leaf121_js_matches($jsVisual, 'Sprache auswählen'), 'JS: Sprache must stay text');

// colour regex untouched: matches colour titles, not the new visual names
check(leaf121_js_matches($jsColour, 'Farbe auswählen'), 'JS: Farbe auswählen stays a colour group');
check(leaf121_js_matches($jsColour, 'Выберите  Цвет'), 'JS: Выберите Цвет stays a colour group');
check(!leaf121_js_matches($jsColour, 'Produktoption auswählen'), 'JS: Produktoption is not a colour group');
check(!leaf121_js_matches($jsColour, 'Выберите  Вариант товара'), 'JS: Вариант товара is not a colour group');

report();
fwrite(STDOUT, "OK: locale visual classification holds in both layers\n");

final class Leaf121FakeProduct
{
    public function __construct(private readonly array $options) {}

    public function getOptions(): array
    {
        return $this->options;
    }
}

final class Leaf121FakeOption
{
    public function __construct(
        private readonly string $id,
        private readonly string $name,
        private readonly string $groupName,
    ) {}

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getGroup(): Leaf121FakeGroup
    {
        return new Leaf121FakeGroup($this->groupName);
    }
}

final class Leaf121FakeGroup
{
    public function __construct(private readonly string $name) {}

    public function getName(): string
    {
        return $this->name;
    }
}
