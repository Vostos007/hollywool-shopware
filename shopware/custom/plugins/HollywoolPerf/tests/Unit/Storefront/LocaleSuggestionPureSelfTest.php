<?php declare(strict_types=1);

/**
 * Pure self-test for the locale suggestion popup.
 *
 * The decision itself runs in the browser, so this test reads the REAL literals
 * out of main.js rather than restating them: a check that keeps its own copy of
 * the rules stops checking anything the moment the two drift apart.
 *
 * Four things fail here if the feature breaks:
 *   1. src/main.js and its dist copy stop being byte-identical — the visual
 *      release broker ships the pair, and half a pair deploys green and dead.
 *   2. The private-path guard stops covering checkout or account under a locale
 *      prefix, so the popup would offer a language mid-order.
 *   3. The offer dictionary names a locale the storefront does not publish, or
 *      loses the country map the owner decided on (FR/BE, DE/AT).
 *   4. A hreflang address stops being scheme-checked before it becomes an
 *      href, which would reopen javascript: and data: as navigation targets.
 *   5. The block starts assigning to location — the accept control is a link
 *      precisely so no script ever navigates to a computed address.
 *   6. The accessibility guarantees the PR review demanded — a 44x44 close
 *      hit area and a polite two-step live-region announcement — quietly
 *      regress.
 *   7. The 204 kill switch stops working: section 7 executes the popup block
 *      itself under Node against stubbed endpoints (204, 200+payload,
 *      timeout, 5xx), so a dead comparison fails the run instead of merely
 *      changing the text it was matched against.
 *
 * Run: php tests/Unit/Storefront/LocaleSuggestionPureSelfTest.php
 *      php tests/Unit/Storefront/LocaleSuggestionPureSelfTest.php --all
 */

$failures = 0;

function check(bool $condition, string $message): void
{
    global $failures;
    if ($condition) {
        return;
    }
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}\n");
    if (!in_array('--all', $_SERVER['argv'] ?? [], true)) {
        exit(1);
    }
}

$pluginRoot = dirname(__DIR__, 3);
$repoRoot = dirname($pluginRoot, 4);
$srcPath = $pluginRoot . '/src/Resources/app/storefront/src/main.js';
$distPath = $pluginRoot . '/src/Resources/app/storefront/dist/storefront/js/hollywool-perf/hollywool-perf.js';
$manifestPath = $repoRoot . '/config/i18n_languages.yaml';

check(is_file($srcPath), "main.js not found at {$srcPath}");
$main = (string) file_get_contents($srcPath);

/* 1. The pair the release broker ships. */
check(is_file($distPath), "dist copy not found at {$distPath}");
check(
    hash_file('sha256', $srcPath) === hash_file('sha256', $distPath),
    'src/main.js and the dist copy differ; the visual release broker ships both and rejects half a pair'
);

/* 2. The private-path guard, taken verbatim from the block. */
check(
    preg_match('#function onPrivatePath\(\) \{\s*return (/.+?/i)\.test\(window\.location\.pathname\);#s', $main, $m) === 1,
    'onPrivatePath() no longer carries a literal regex this test can read'
);
$jsRegex = $m[1] ?? '';
$phpRegex = '#' . substr($jsRegex, 1, strrpos($jsRegex, '/') - 1) . '#i';

foreach (['/checkout/cart', '/fr/checkout/confirm', '/de/account/order', '/ru/account', '/account/profile'] as $blocked) {
    check(preg_match($phpRegex, $blocked) === 1, "the popup would still appear on {$blocked}");
}
foreach (['/', '/fr/', '/de/West-Yorkshire-Spinners-Morris-DK/HW-X', '/Yarn/Fiber/Alpaca/', '/ru/search'] as $allowed) {
    check(preg_match($phpRegex, $allowed) === 0, "the popup is suppressed on {$allowed}, where it belongs");
}

/* 3. The offer dictionary, against the locales the storefront actually publishes. */
check(
    preg_match('#var OFFERS = \{(.+?)\n        \};#s', $main, $m) === 1,
    'the OFFERS dictionary is no longer a literal this test can read'
);
$offersBlock = $m[1] ?? '';
preg_match_all("#'([a-z]{2}-[A-Z]{2})':\s*\{\s*countries: \[([^\]]*)\],\s*languages: \[([^\]]*)\],#", $offersBlock, $entries, PREG_SET_ORDER);
check($entries !== [], 'no offer entries parsed out of OFFERS');

$offers = [];
foreach ($entries as $entry) {
    preg_match_all("#'([A-Z]{2})'#", $entry[2], $countries);
    preg_match_all("#'([a-z]{2})'#", $entry[3], $languages);
    $offers[$entry[1]] = ['countries' => $countries[1], 'languages' => $languages[1]];
}

check(($offers['fr-FR']['countries'] ?? []) === ['FR', 'BE'], 'fr-FR must answer for France and Belgium');
check(($offers['de-DE']['countries'] ?? []) === ['DE', 'AT'], 'de-DE must answer for Germany and Austria');
check(($offers['ru-RU']['countries'] ?? null) === [], 'ru-RU must map no country: delivery runs inside the EU only');
check(($offers['en-GB']['countries'] ?? null) === [], 'en-GB is the fallback locale and must not be reached by country');
foreach ($offers as $locale => $entry) {
    check($entry['languages'] !== [], "{$locale} offers no browser language, so it can never be chosen");
}

/* A locale offered but not published would advertise a storefront that is still
   being prepared — the fail-closed guarantee LocaleSurfacePolicy exists for. */
check(is_file($manifestPath), "language manifest not found at {$manifestPath}");
$manifest = (string) file_get_contents($manifestPath);
$languagesSection = substr($manifest, (int) strpos($manifest, "\nlanguages:"));
preg_match_all('#^  - locale: ([a-z]{2}-[A-Z]{2})$#m', $languagesSection, $declared);
$published = $declared[1];
check($published !== [], 'no locales parsed out of config/i18n_languages.yaml');
foreach (array_keys($offers) as $locale) {
    check(in_array($locale, $published, true), "OFFERS names {$locale}, which config/i18n_languages.yaml does not publish");
}

/* 4. The address taken out of the DOM passes a scheme check before it becomes
      an href, so javascript: and data: can never be navigated to. */
check(
    preg_match('#function navigableHref\(href\) \{(.+?)\n        \}#s', $main, $m) === 1,
    'navigableHref() is gone; hreflang addresses would reach href unchecked'
);
$guard = $m[1] ?? '';
check(
    str_contains($guard, "url.protocol === 'https:'") && str_contains($guard, "url.protocol === 'http:'"),
    'navigableHref() no longer allow-lists http and https'
);
check(
    preg_match('#var href = navigableHref\(links\[i\]\.getAttribute\(.href.\) \|\| ..\);#', $main) === 1,
    'alternates() reads href without passing it through navigableHref()'
);

/* 5. No script-driven navigation anywhere in the block. */
$blockStart = strpos($main, 'var COOKIE_NAME = ');
check($blockStart !== false, 'the locale suggestion block is missing from main.js');
$block = substr($main, (int) $blockStart);
check(!str_contains($block, 'location.href ='), 'the block assigns to location.href; the accept control must stay a plain link');
check(!str_contains($block, 'location.assign'), 'the block calls location.assign; the accept control must stay a plain link');
check(!str_contains($block, 'location.replace'), 'the block calls location.replace; the accept control must stay a plain link');

/* 6. Accessibility guarantees from the PR review threads. */
check(
    preg_match('#\.hw-ls__close\{[^}]*width:44px;height:44px;#s', $main) === 1,
    'the close control no longer keeps a 44x44 hit area'
);
check(
    str_contains($block, "setAttribute('aria-live', 'polite')"),
    'the panel is no longer announced as a polite live region'
);
check(
    preg_match('#requestAnimationFrame\(function \(\) \{\s*fill\(panel, locale, url\);#s', $block) === 1,
    'the panel content is not added on the frame after the empty live region entered the document'
);
check(!str_contains($block, '.focus('), 'the block moves focus; the panel must appear without stealing it');

/* 7. Kill switch executed, not read. The text checks this section used to
      carry could not tell a live branch from a dead one: `2040` still
      contains `204`, so a mutated comparison stayed green. Instead the popup
      block itself — the self-contained IIFE main.js ends with — runs under
      Node against four stubbed endpoints, and the panel's presence in the
      document is the verdict:
        204       -> finish({ disabled: true }) -> panel never enters the DOM
        200+body  -> country from payload      -> panel shown
        timeout   -> COUNTRY_TIMEOUT_MS timer  -> panel shown (language fallback)
        5xx       -> non-200 branch            -> panel shown
      The stubs walk the block through the same gates a visitor hits (cookie,
      private path, consent banner, hreflang alternates, browser languages),
      so "shown" means start() reached show(), not that a string was found. */
$nodeBin = trim((string) shell_exec('command -v node 2>/dev/null'));
check($nodeBin !== '', 'node is not on PATH; the 204 gate can be read here but not executed');

if ($nodeBin !== '') {
    $iifeStart = strrpos(substr($main, 0, (int) $blockStart), '(function () {');
    check($iifeStart !== false, 'the locale suggestion IIFE could not be located before COOKIE_NAME');
    $iife = substr($main, (int) $iifeStart);
    check(
        substr(rtrim($iife), -5) === '})();',
        'the locale suggestion block is no longer the last statement of main.js and cannot be executed in isolation'
    );

    $harness = <<<'JS'
'use strict';
const scenario = process.argv[2] || '';

function fakeElement(attributes) {
  const element = {
    attributes: attributes || {},
    style: { setProperty() {}, removeProperty() {} },
    classList: { add() {}, remove() {}, contains() { return false; } },
    setAttribute(name, value) { element.attributes[name] = String(value); },
    getAttribute(name) { return name in element.attributes ? element.attributes[name] : null; },
    appendChild(child) { child.parentNode = element; return child; },
    removeChild(child) { if (child.parentNode === element) child.parentNode = null; return child; },
    addEventListener() {},
    removeEventListener() {}
  };
  return element;
}

function installGlobal(name, value) {
  Object.defineProperty(globalThis, name, { value: value, configurable: true });
}

const htmlElement = fakeElement({ lang: 'en-GB' });
const headElement = fakeElement();
const bodyElement = fakeElement();
let panelsInDocument = 0;
const appendToBody = bodyElement.appendChild.bind(bodyElement);
bodyElement.appendChild = function (child) {
  panelsInDocument += 1;
  return appendToBody(child);
};

const alternateLinks = [
  fakeElement({ hreflang: 'fr-FR', href: 'https://hollywool.eu/fr/' }),
  fakeElement({ hreflang: 'de-DE', href: 'https://hollywool.eu/de/' })
];

installGlobal('document', {
  cookie: '',
  readyState: 'complete',
  documentElement: htmlElement,
  head: headElement,
  body: bodyElement,
  createElement() { return fakeElement(); },
  querySelector() { return null; },
  querySelectorAll(selector) {
    return selector === 'link[rel="alternate"][hreflang]' ? alternateLinks : [];
  },
  addEventListener() {}
});

const responders = {
  '204': () => Promise.resolve({ status: 204 }),
  '200-body': () => Promise.resolve({ status: 200, json: () => Promise.resolve({ country: 'DE' }) }),
  'timeout': () => new Promise(() => {}),
  '500': () => Promise.resolve({ status: 500 })
};
if (!responders[scenario]) {
  throw new Error('unknown scenario: ' + scenario);
}
let fetchSettled = false;

installGlobal('window', {
  location: { href: 'https://hollywool.eu/', protocol: 'https:', pathname: '/' },
  innerWidth: 1024,
  setTimeout: function () { return setTimeout.apply(null, arguments); },
  clearTimeout: function () { return clearTimeout.apply(null, arguments); },
  requestAnimationFrame: function (callback) { callback(); },
  fetch: function () {
    return responders[scenario]().then(
      function (value) { fetchSettled = true; return value; },
      function (error) { fetchSettled = true; throw error; }
    );
  },
  addEventListener() {}
});

installGlobal('navigator', { language: 'de-DE', languages: ['de-DE'] });

(async function () {
__HW_LOCALE_BLOCK_575__

  const startedAt = Date.now();
  while (panelsInDocument === 0) {
    if (Date.now() - startedAt > 3000) { break; }
    if (fetchSettled && Date.now() - startedAt > 150) { break; }
    await new Promise(function (resolve) { setTimeout(resolve, 20); });
  }
  console.log(panelsInDocument > 0 ? 'shown' : 'hidden');
})();
JS;

    $harness = str_replace('__HW_LOCALE_BLOCK_575__', $iife, $harness);
    $harnessPath = tempnam(sys_get_temp_dir(), 'hw-ls-575-');
    file_put_contents($harnessPath, $harness);
    try {
        foreach (
            [
                ['204', 'hidden', 'the kill switch must hide the panel'],
                ['200-body', 'shown', 'a country payload must show the panel'],
                ['timeout', 'shown', 'a timed-out endpoint must still offer the language'],
                ['500', 'shown', 'a 5xx must still offer the language'],
            ] as [$scenario, $expected, $why]
        ) {
            $scenarioLines = [];
            exec(
                escapeshellarg($nodeBin) . ' ' . escapeshellarg($harnessPath) . ' ' . escapeshellarg($scenario) . ' 2>&1',
                $scenarioLines,
                $scenarioCode
            );
            $scenarioOut = trim(implode("\n", $scenarioLines));
            check(
                $scenarioCode === 0 && $scenarioOut === $expected,
                "scenario {$scenario}: expected the popup " . ($expected === 'shown' ? 'shown' : 'hidden')
                    . " ({$why}), got exit {$scenarioCode}: {$scenarioOut}"
            );
        }
    } finally {
        unlink($harnessPath);
    }
}

if ($failures > 0) {
    fwrite(STDERR, "\n{$failures} check(s) failed\n");
    exit(1);
}

echo "ok: locale suggestion — pair identical, private paths guarded, " . count($offers) . " offers all published, no scripted navigation, kill switch executed (204 hidden; 200/timeout/5xx shown)\n";
