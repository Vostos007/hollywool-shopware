<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * What the kit page shows around the form: a short breadcrumb name, key facts, badges, the finished size of each recipe,
 * ready shade pairs, the shades a fresh page opens with, the "what else you need" list and the
 * colour try-on files. It is content of the pattern product (custom field
 * `hollywool_kit_presentation`, edited like any product text), not a schema of its own.
 *
 * Nothing here prices, reserves or adds anything. Shades are named by product number; the
 * loader turns them into variant ids of the recipe and drops any that the recipe does not offer
 * or cannot fill, so a stale entry shows nothing instead of a wrong choice.
 */
final class KitPresentation
{
    public const CUSTOM_FIELD = 'hollywool_kit_presentation';

    private const MAX_TEXT = 300;
    private const MAX_ITEMS = 8;

    /**
     * @return array{
     *   crumb: string,
     *   facts: string,
     *   badges: list<string>,
     *   includedNote: string,
     *   sizes: array<string, array{girth: int}>,
     *   presets: list<array{label: string, roles: array<string, string>}>,
     *   defaults: array<string, string>,
     *   guide: list<array{term: string, text: string}>,
     *   guideNote: string,
     *   roleLabels: array<string, string>,
     *   tryOn: array{textile: string, yoke: string, frame: array{x: int, y: int, w: int, h: int}, design: array{x: int, y: int, w: int, h: int}, yokePath: string, zones?: string}|null
     * }
     */
    public static function fromCustomFields(mixed $customFields): array
    {
        $raw = \is_array($customFields) ? ($customFields[self::CUSTOM_FIELD] ?? null) : null;
        if (\is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        $raw = \is_array($raw) ? $raw : [];

        $sizes = [];
        foreach (\is_array($raw['sizes'] ?? null) ? $raw['sizes'] : [] as $label => $size) {
            $girth = \is_array($size) ? ($size['girth'] ?? null) : $size;
            // PHP turns a numeric size label such as "42" into an int key; it is still a label
            $label = \is_int($label) ? (string) $label : $label;
            if (\is_string($label) && $label !== '' && is_numeric($girth) && (int) $girth > 0 && (int) $girth < 400) {
                $sizes[$label] = ['girth' => (int) $girth];
            }
        }
        // Fallback: if recipe sizes JSON on the product carries finished girth or body_width,
        // use it for any size label not already present in hollywool_kit_presentation.sizes.
        $sizesJson = \is_array($customFields) ? ($customFields[KitCustomFieldSchema::FIELD_SIZES_JSON] ?? null) : null;
        if (\is_string($sizesJson)) {
            $sizesJson = json_decode($sizesJson, true);
        }
        if (\is_array($sizesJson)) {
            foreach ($sizesJson as $row) {
                if (!\is_array($row)) {
                    continue;
                }
                $label = $row['size_label'] ?? $row['sizeLabel'] ?? $row['label'] ?? null;
                $label = \is_int($label) ? (string) $label : $label;
                if (!\is_string($label) || $label === '' || isset($sizes[$label])) {
                    continue;
                }
                $girth = $row['girth'] ?? $row['girth_cm'] ?? null;
                if ($girth === null && is_numeric($row['body_width'] ?? null)) {
                    $girth = (int) round((float) $row['body_width'] * 2);
                }
                if (is_numeric($girth) && (int) $girth > 0 && (int) $girth < 400) {
                    $sizes[$label] = ['girth' => (int) $girth];
                }
            }
        }

        $presets = [];
        foreach (self::list($raw['presets'] ?? null) as $preset) {
            $label = \is_array($preset) ? self::text($preset['label'] ?? null) : '';
            $roles = \is_array($preset) ? self::roleMap($preset['roles'] ?? null) : [];
            if ($label !== '' && $roles !== []) {
                $presets[] = ['label' => $label, 'roles' => $roles];
            }
        }

        $guide = [];
        foreach (self::list($raw['guide'] ?? null) as $row) {
            $term = \is_array($row) ? self::text($row['term'] ?? ($row[0] ?? null)) : '';
            $text = \is_array($row) ? self::text($row['text'] ?? ($row[1] ?? null)) : '';
            if ($term !== '' && $text !== '') {
                $guide[] = ['term' => $term, 'text' => $text];
            }
        }

        return [
            'title' => self::text($raw['title'] ?? null),
            'crumb' => self::text($raw['crumb'] ?? null),
            'facts' => self::text($raw['facts'] ?? null),
            'badges' => array_values(array_filter(array_map(self::text(...), self::list($raw['badges'] ?? null)))),
            'includedNote' => self::text($raw['includedNote'] ?? null),
            'sizes' => $sizes,
            'presets' => $presets,
            'defaults' => self::roleMap($raw['defaults'] ?? null),
            'guide' => $guide,
            'guideNote' => self::text($raw['guideNote'] ?? null),
            'roleLabels' => array_filter(array_map(self::text(...), \is_array($raw['roleLabels'] ?? null) ? array_filter($raw['roleLabels'], 'is_string') : [])),
            'tryOn' => self::tryOn($raw['tryOn'] ?? null),
        ];
    }

    /**
     * Short garment name for H1 and breadcrumb: uses presentation crumb when set, otherwise strips
     * the PDF/pattern suffix ("— описание вязания спицами (PDF)", "— Knitting Pattern (PDF)", etc.)
     * from the pattern product name.
     */
    public static function shortPatternName(string $patternName, string $crumb = ''): string
    {
        $crumb = trim($crumb);
        if ($crumb !== '') {
            return $crumb;
        }
        $name = trim($patternName);
        if ($name === '') {
            return '';
        }
        $stripped = preg_replace(
            // A hyphen is the separator only with a space on at least one side (any em/en dash is): the hyphen
            // in «Свитер-лопапейса» is part of the name.
            '/(?:\s*[—–]\s*|\s+-\s*|\s*-\s+).*?(?:pdf|pattern|описани|схем|strickanleitung|anleitung|mod[eè]le|patron).*$/iu',
            '',
            $name,
        );
        if (\is_string($stripped) && trim($stripped) !== '') {
            $name = trim($stripped);
        }
        $strippedPdf = preg_replace('/\s*\(?\bpdf\b\)?\s*$/iu', '', $name);
        if (\is_string($strippedPdf) && trim($strippedPdf) !== '') {
            $name = trim($strippedPdf);
        }

        // trim() works on bytes: «—» in its mask strips the 0x80 byte that ends «р». Match characters.
        return (string) preg_replace('/^[\s—–\-·:]+|[\s—–\-·:]+$/u', '', $name);
    }

    /**
     * Lookup finished-garment girth (cm) for a size label, tolerating ASCII hyphen vs en/em-dash
     * and surrounding whitespace differences.
     *
     * @param array<string, array{girth: int}> $sizes
     */
    public static function girthForSize(array $sizes, string $sizeLabel): ?int
    {
        if (isset($sizes[$sizeLabel]['girth'])) {
            return $sizes[$sizeLabel]['girth'];
        }
        $normalize = static fn (string $s): string => preg_replace('/\s*[–—−-]\s*/u', '-', trim($s)) ?? trim($s);
        $needle = $normalize($sizeLabel);
        foreach ($sizes as $label => $row) {
            if ($normalize((string) $label) === $needle) {
                return $row['girth'];
            }
        }

        return null;
    }

    /**
     * Body chest and finished width row of a size. The live label may carry a parenthesis with
     * the chest ("42–44 (80–88 cm)", "S (EU 42–44, 82–88 cm)"): both sides match on the leading
     * size token before the parenthesis, tolerating ASCII hyphen vs en/em-dash like girthForSize.
     *
     * @param list<array{label: string, body: array{int, int}, width: array{int, int}}> $rows
     *
     * @return array{body: array{int, int}, width: array{int, int}}|null
     */
    public static function measuresForSize(array $rows, string $sizeLabel): ?array
    {
        $normalize = static fn (string $s): string => trim((string) preg_replace('/\s+/', ' ',
            (string) preg_replace('/\s*[–—−-]\s*/u', '-', trim($s))
        ));
        $token = static fn (string $s): string => $normalize((string) preg_replace('/\(.*$/u', '', $s));
        $needle = $token($sizeLabel);
        if ($needle === '') {
            return null;
        }
        foreach ($rows as $row) {
            if (!\is_array($row) || !isset($row['label'], $row['body'], $row['width'])) {
                continue;
            }
            if ($token((string) $row['label']) === $needle) {
                return ['body' => $row['body'], 'width' => $row['width']];
            }
        }

        return null;
    }

    /**
     * Role key => variant id for the given product numbers, keeping only variants the role offers
     * and can fill with its quantity. All or nothing: a pair with one missing shade is no pair.
     *
     * @param array<string, string> $numbers role key => product number
     * @param array<string, list<string>> $optionsByRole
     * @param array<string, string> $idByNumber product number => variant id
     * @param array<string, int> $stock variant id => available stock
     * @param array<string, int> $quantities role key => quantity
     *
     * @return array<string, string>|null null when one of the roles cannot take its shade
     */
    public static function resolve(array $numbers, array $optionsByRole, array $idByNumber, array $stock, array $quantities): ?array
    {
        $out = [];
        foreach ($numbers as $role => $number) {
            $id = $idByNumber[$number] ?? null;
            if ($id === null || !\in_array($id, $optionsByRole[$role] ?? [], true) || ($stock[$id] ?? 0) < ($quantities[$role] ?? \PHP_INT_MAX)) {
                return null;
            }
            $out[$role] = $id;
        }

        return $out === [] ? null : $out;
    }

    /**
     * Fallback try-on descriptor from the plugin's bundled `kit-fit/<patternKey>/zones.json`
     * when the pattern product custom field does not carry `tryOn` (or omits `zones`).
     *
     * @return array{textile: string, yoke: string, frame: array{x: int, y: int, w: int, h: int}, design: array{x: int, y: int, w: int, h: int}, yokePath: string, zones: string, ownPhoto?: true, galleryPosition?: int}|null
     */
    public static function tryOnFromDisk(string $patternKey, string $kitFitDir): ?array
    {
        if (!preg_match('/^[a-z0-9-]+$/', $patternKey)) {
            return null;
        }
        $dir = rtrim($kitFitDir, '/') . '/' . $patternKey;
        $zonesFile = $dir . '/zones.json';
        if (!is_file($zonesFile) || !is_file($dir . '/yoke.png')) {
            return null;
        }
        $raw = @file_get_contents($zonesFile);
        if (!\is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (!\is_array($data)) {
            return null;
        }
        // The photo is the one zones.json names (a gallery cut-out ships WebP, a close-up PNG),
        // never whichever file happens to lie beside it.
        $textile = basename(\is_string($data['photo'] ?? null) ? $data['photo'] : 'textile.png');
        if (!\in_array($textile, ['textile.png', 'textile.webp'], true) || !is_file($dir . '/' . $textile)) {
            return null;
        }
        $w = isset($data['w']) && is_numeric($data['w']) ? (int) $data['w'] : 0;
        $h = isset($data['h']) && is_numeric($data['h']) ? (int) $data['h'] : 0;
        $zones = $data['zones'] ?? null;
        if ($w <= 0 || $h <= 0 || !\is_array($zones) || $zones === []) {
            return null;
        }
        $rect = ['x' => 0, 'y' => 0, 'w' => $w, 'h' => $h];
        $out = [
            'textile' => $patternKey . '/' . $textile,
            'yoke' => $patternKey . '/yoke.png',
            'frame' => $rect,
            'design' => $rect,
            'yokePath' => 'M0 0Z',
            'zones' => $patternKey . '/zones.json',
        ];
        // A bundle cut out of one gallery photo (scripts/kit_tryon/prepare_cutout.py) names that
        // photo in `source`: its textile is then the very picture the page shows as "original",
        // and the generic drawn pullover is not this kit's garment.
        $position = $data['source']['galleryPosition'] ?? null;
        if (\is_int($position) && $position > 0) {
            $out['ownPhoto'] = true;
            $out['galleryPosition'] = $position;
        }

        return $out;
    }

    /**
     * Build up to $limit ready colour pairs from real selectable yarn options when the pattern
     * product has no custom-field presets (or none are in stock). Every returned pair uses only
     * selectable options (stock >= role quantity) and distinct shades where possible.
     *
     * @param list<array{key: string, options: list<array{id: string, label: string, lightness: ?float}>}> $yarnRoles
     *
     * @return list<array{label: string, roles: array<string, string>}>
     */
    public static function autoPresets(array $yarnRoles, int $limit = 3): array
    {
        if (\count($yarnRoles) < 2 || $limit <= 0) {
            return [];
        }
        $primary = $yarnRoles[0];
        $secondary = $yarnRoles[1];
        $optsA = $primary['options'];
        $optsB = $secondary['options'];
        if ($optsA === [] || $optsB === []) {
            return [];
        }

        // Order by measured lightness (dark -> light) when available, preserving input order as tie-breaker.
        $sortByLightness = static function (array $opts): array {
            $indexed = [];
            foreach (array_values($opts) as $idx => $opt) {
                $indexed[] = ['idx' => $idx, 'opt' => $opt];
            }
            usort($indexed, static function (array $a, array $b): int {
                $la = $a['opt']['lightness'];
                $lb = $b['opt']['lightness'];
                if ($la !== null && $lb !== null && abs($la - $lb) > 1e-6) {
                    return $la <=> $lb;
                }

                return $a['idx'] <=> $b['idx'];
            });

            return array_map(static fn (array $row): array => $row['opt'], $indexed);
        };

        $a = $sortByLightness($optsA);
        $b = $sortByLightness($optsB);
        $na = \count($a);
        $nb = \count($b);

        // Candidate index pairs: light+dark, mid+light, dark+mid (high contrast across the real palette).
        $candidates = [
            [$na - 1, 0],
            [(int) floor($na / 2), $nb - 1],
            [0, (int) floor($nb / 2)],
            [$na - 1, (int) floor($nb / 2)],
            [(int) floor($na / 2), 0],
        ];

        $out = [];
        $seen = [];
        $addPair = static function (array $optA, array $optB) use (&$out, &$seen, $primary, $secondary, $limit): void {
            if (\count($out) >= $limit) {
                return;
            }
            if ($optA['id'] === $optB['id']) {
                return;
            }
            $sig = $optA['id'] . '|' . $optB['id'];
            if (isset($seen[$sig])) {
                return;
            }
            $seen[$sig] = true;
            $out[] = [
                'label' => $optA['label'] . ' + ' . $optB['label'],
                'roles' => [
                    $primary['key'] => $optA['id'],
                    $secondary['key'] => $optB['id'],
                ],
            ];
        };

        foreach ($candidates as [$ia, $ib]) {
            $addPair($a[$ia], $b[$ib]);
        }
        // If distinct-shade candidates still yielded fewer than $limit, fill from remaining combinations.
        if (\count($out) < $limit) {
            foreach ($a as $optA) {
                foreach (array_reverse($b) as $optB) {
                    $addPair($optA, $optB);
                    if (\count($out) >= $limit) {
                        break 2;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * The shade colour for a sketch zone: the option's own colour code, else its measured
     * hollywool_shade_oklab converted the same way kit-media.js does (OKLab -> linear sRGB,
     * chroma bisection onto the gamut at fixed lightness and hue, sRGB gamma).
     */
    public static function shadeHex(mixed $colorHex, mixed $oklab): ?string
    {
        if (\is_string($colorHex) && preg_match('/^#[0-9a-fA-F]{6}\z/', $colorHex)) {
            return strtolower($colorHex);
        }
        // Only a plain [L, a, b] list, as kit-media.js accepts: no keyed or sparse arrays.
        if (!\is_array($oklab) || !array_is_list($oklab) || \count($oklab) !== 3) {
            return null;
        }
        $lab = $oklab;
        foreach ($lab as $v) {
            if (!\is_int($v) && !\is_float($v) || !is_finite((float) $v)) {
                return null;
            }
        }
        [$l, $a, $b] = array_map('floatval', $lab);
        if ($l < 0.0 || $l > 1.0 || abs($a) > 0.5 || abs($b) > 0.5) {
            return null;
        }
        $linear = static function (float $L, float $A, float $B): array {
            $lc = ($L + 0.3963377774 * $A + 0.2158037573 * $B) ** 3;
            $mc = ($L - 0.1055613458 * $A - 0.0638541728 * $B) ** 3;
            $sc = ($L - 0.0894841775 * $A - 1.2914855480 * $B) ** 3;

            return [
                4.0767416621 * $lc - 3.3077115913 * $mc + 0.2309699292 * $sc,
                -1.2684380046 * $lc + 2.6097574011 * $mc - 0.3413193965 * $sc,
                -0.0041960863 * $lc - 0.7034186147 * $mc + 1.7076147010 * $sc,
            ];
        };
        $fits = static fn (array $c): bool => min($c) >= 0.0 && max($c) <= 1.0;
        $rgb = $linear($l, $a, $b);
        if (!$fits($rgb)) {
            $lo = 0.0;
            $hi = 1.0;
            for ($j = 0; $j < 12; ++$j) {
                $m = ($lo + $hi) / 2;
                if ($fits($linear($l, $a * $m, $b * $m))) {
                    $lo = $m;
                } else {
                    $hi = $m;
                }
            }
            $rgb = $linear($l, $a * $lo, $b * $lo);
        }
        $hex = '#';
        foreach ($rgb as $c) {
            $x = min(1.0, max(0.0, $c));
            $x = $x <= 0.0031308 ? 12.92 * $x : 1.055 * $x ** (1 / 2.4) - 0.055;
            $hex .= str_pad(dechex((int) round(255 * $x)), 2, '0', STR_PAD_LEFT);
        }

        return $hex;
    }

    /** @return array<string, string> */
    private static function roleMap(mixed $value): array
    {
        $out = [];
        foreach (\is_array($value) ? $value : [] as $role => $number) {
            if (\is_string($role) && preg_match('/^[a-z0-9_-]{1,64}$/', $role) && \is_string($number) && $number !== '' && \strlen($number) <= 64) {
                $out[$role] = $number;
            }
        }

        return $out;
    }

    /** @return list<mixed> */
    private static function list(mixed $value): array
    {
        return \is_array($value) ? \array_slice(array_values($value), 0, self::MAX_ITEMS) : [];
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? mb_substr(trim($value), 0, self::MAX_TEXT) : '';
    }

    /** @return array{textile: string, yoke: string, frame: array{x: int, y: int, w: int, h: int}, design: array{x: int, y: int, w: int, h: int}, yokePath: string, zones?: string}|null */
    private static function tryOn(mixed $value): ?array
    {
        if (!\is_array($value)) {
            return null;
        }
        $file = static fn (mixed $f): ?string => \is_string($f) && preg_match('#^[a-z0-9-]+/[a-z0-9-]+\.(png|webp)$#', $f) ? $f : null;
        $rect = static function (mixed $r): ?array {
            if (!\is_array($r)) {
                return null;
            }
            $out = [];
            foreach (['x', 'y', 'w', 'h'] as $k) {
                if (!is_numeric($r[$k] ?? null)) {
                    return null;
                }
                $out[$k] = (int) $r[$k];
            }

            return $out['w'] > 0 && $out['h'] > 0 ? $out : null;
        };
        $textile = $file($value['textile'] ?? null);
        $yoke = $file($value['yoke'] ?? null);
        $frame = $rect($value['frame'] ?? null);
        $design = $rect($value['design'] ?? null);
        $path = \is_string($value['yokePath'] ?? null) && preg_match('/^[MLHVCQZ0-9 .\-]{1,2000}$/', $value['yokePath']) ? $value['yokePath'] : null;
        if ($textile === null || $yoke === null || $frame === null || $design === null || $path === null) {
            return null;
        }

        $out = ['textile' => $textile, 'yoke' => $yoke, 'frame' => $frame, 'design' => $design, 'yokePath' => $path];
        // Zone masks and their mean colours (scripts/kit_tryon/prepare_masks.py): only with them
        // the page offers the photo try-on. Kept out of the result when absent or malformed.
        $zones = $value['zones'] ?? null;
        if (\is_string($zones) && preg_match('#^[a-z0-9-]+/[a-z0-9-]+\.json$#', $zones)) {
            $out['zones'] = $zones;
        }

        return $out;
    }
}
