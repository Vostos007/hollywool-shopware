<?php declare(strict_types=1);

/**
 * Roles worked held together with the main yarn (one colour, not a contrast), checked by
 * behaviour: the mark file, the kit page view (held roles, no shade pairs, saved ones too), the
 * colour counts of /kits/ and of the yarn card (a fake DBAL connection), and the role names the
 * kit page template renders (its own set-statements run through Twig from the vendored Shopware
 * 6.7.12.1 stand). Run: php this file
 */

namespace Doctrine\DBAL {
    final class Connection
    {
        /** @param array<string, list<array<string, mixed>>> $tables */
        public function __construct(private readonly array $tables)
        {
        }

        /** @return list<mixed> */
        public function fetchFirstColumn(string $sql, array $params = []): array
        {
            return array_values(array_unique(array_column($this->tables['recipes'], 'pattern_key')));
        }

        /** @return list<array<string, mixed>> */
        public function fetchAllAssociative(string $sql, array $params = []): array
        {
            $ids = array_values($params);
            if (str_contains($sql, 'AS yarn_role_count')) {
                // publishedPatternsForList(): one row per recipe, its yarn roles counted and
                // their keys joined in key order, as MySQL's COUNT / GROUP_CONCAT give them.
                $rows = [];
                foreach ($this->tables['recipes'] as $r) {
                    $keys = array_column(array_filter($this->tables['roles'], static fn (array $ro): bool => $ro['recipe_id'] === $r['id'] && $ro['kind'] === 'yarn'), 'role_key');
                    sort($keys);
                    $rows[] = ['id' => $r['id'], 'pattern_key' => $r['pattern_key'], 'recipe_key' => $r['recipe_key'], 'pattern_product_id' => $r['pattern_product_id'],
                        'yarn_role_count' => \count($keys)];
                    if (str_contains($sql, 'GROUP_CONCAT(ro.role_key')) {
                        $rows[\array_key_last($rows)]['yarn_role_keys'] = $keys === [] ? null : implode(',', $keys);
                    }
                }

                return $rows;
            }
            if (str_contains($sql, 'WHERE pattern_key')) {
                return array_values(array_filter($this->tables['recipes'], static fn (array $r): bool => $r['pattern_key'] === ($params['key'] ?? null)));
            }
            if (str_contains($sql, 'FROM hollywool_kit_recipe_role_option')) {
                return [];
            }
            if (str_contains($sql, 'FROM hollywool_kit_recipe_role')) {
                return array_values(array_filter($this->tables['roles'], static fn (array $r): bool => \in_array($r['recipe_id'], $ids, true)));
            }

            throw new \LogicException('Unexpected SQL: ' . $sql);
        }
    }
}

namespace {
    use Doctrine\DBAL\Connection;
    use Hollywool\KnittingKits\Kit\KitHeldTogether;
    use Hollywool\KnittingKits\Kit\KitListBuilder;
    use Hollywool\KnittingKits\Service\KitCatalogReader;

    $root = dirname(__DIR__, 3);
    spl_autoload_register(static function (string $class) use ($root): void {
        $prefix = 'Hollywool\\KnittingKits\\';
        if (str_starts_with($class, $prefix)) {
            $file = $root . '/src/' . str_replace('\\', '/', substr($class, \strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    });
    $failures = 0;
    $check = static function (bool $cond, string $msg) use (&$failures): void {
        if (!$cond) {
            ++$failures;
            fwrite(STDERR, "ПРОВАЛ: $msg\n");
        }
    };

    $dir = sys_get_temp_dir() . '/hw-held-' . bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir . '/held.json', json_encode([
        '_source' => 'test',
        'alpha' => ['contrast_1' => ['with' => 'main', 'page' => 2]],
        'beta' => ['main' => ['with' => 'contrast_1'], 'contrast_2' => ['with' => 'contrast_2'], 'contrast_3' => ['page' => 2]],
        'gamma' => [],
        'Bad Key' => ['contrast_1' => ['with' => 'main']],
    ]));
    $lib = new KitHeldTogether($dir . '/held.json');

    // 1. The mark file.
    $check($lib->rolesFor('alpha') === ['contrast_1'], 'a marked role is found by pattern key');
    $check($lib->rolesFor('beta') === [], 'main, a self-reference and an entry without "with" are refused');
    $check($lib->rolesFor('Bad Key') === [] && $lib->rolesFor('../alpha') === [] && $lib->rolesFor(null) === [], 'bad keys mark nothing');
    $check((new KitHeldTogether($dir . '/missing.json'))->rolesFor('alpha') === [], 'no file, no roles');
    file_put_contents($dir . '/broken.json', '{not json');
    $check((new KitHeldTogether($dir . '/broken.json'))->rolesFor('alpha') === [], 'a broken file marks nothing');
    $shipped = new KitHeldTogether();
    foreach (['artilia-hat', 'mittens-for-everyone', 'oh-my-hood'] as $key) {
        $check($shipped->rolesFor($key) === ['contrast_1'], "$key: the mohair strand is held together with main (PDF p. 2)");
        $zones = json_decode((string) file_get_contents($root . "/src/Resources/public/kit-fit/$key/zones.json"), true);
        $check(array_column($zones['zones'] ?? [], 'role') === ['main'], "$key: the try-on has the main zone only");
    }
    foreach (['crystal', 'snowberry', 'skier-hat', 'shima-socks', 'semiprecious', 'element-shawl', 'tiftik-hat'] as $key) {
        $check($shipped->rolesFor($key) === [], "$key: real colour roles stay contrasts");
    }

    // 2. The kit page view: held roles the recipe has; no pairs at all, saved or generated.
    $pair = ['label' => 'white + black', 'roles' => ['main' => 'a', 'contrast_1' => 'b'], 'products' => [], 'current' => false];
    $view = ['roles' => [['key' => 'main'], ['key' => 'contrast_1'], ['key' => 'needle_main']], 'presets' => [$pair]];
    $out = $lib->apply('alpha', $view);
    $check($out['heldRoles'] === ['contrast_1'], 'the view lists the held role');
    $check($out['presets'] === [], 'a saved pair is not shown for a kit with a held strand');
    $out = $lib->apply('alpha', ['roles' => [['key' => 'main'], ['key' => 'contrast_2']], 'presets' => [$pair]]);
    $check($out['heldRoles'] === [] && $out['presets'] === [$pair], 'a marked role the recipe lacks changes nothing');
    $out = $lib->apply('gamma', $view);
    $check($out['heldRoles'] === [] && $out['presets'] === [$pair], 'an unmarked kit keeps its pairs');
    $out = $shipped->apply('artilia-hat', $view);
    $check($out['heldRoles'] === ['contrast_1'] && $out['presets'] === [], 'artilia-hat: no pairs, held mohair');

    // 3. /kits/ cards: a held role is counted off only when the size has it.
    $pid = str_repeat('a', 32);
    $products = [$pid => new stdClass()];
    $card = static fn (string $key, array $recipe): array => ['patternKey' => $key, 'recipes' => [['patternProductId' => $pid] + $recipe]];
    $cards = KitListBuilder::build([
        $card('alpha', ['yarnRoleKeys' => ['contrast_1', 'main'], 'yarnRoleCount' => 2]),
        $card('alpha', ['yarnRoleKeys' => ['contrast_2', 'main'], 'yarnRoleCount' => 2]),
        $card('gamma', ['yarnRoleKeys' => ['contrast_1', 'main'], 'yarnRoleCount' => 2]),
        $card('alpha', ['roles' => [['key' => 'main', 'kind' => 'yarn'], ['key' => 'contrast_1', 'kind' => 'yarn'], ['key' => 'needle_main', 'kind' => 'needle']]]),
        $card('alpha', ['yarnRoleCount' => 3]),
        $card('gamma', ['yarnRoleKeys' => [], 'yarnRoleCount' => 1]),
        $card('gamma', ['roles' => [['kind' => 'yarn'], ['kind' => 'yarn'], ['key' => 'main', 'kind' => 'yarn']]]),
        $card('alpha', ['roles' => [['kind' => 'yarn'], ['kind' => 'yarn'], ['key' => 'contrast_1', 'kind' => 'yarn']]]),
    ], $products, $lib);
    $check(array_column($cards, 'colourCount') === [1, 2, 2, 1, 3, 1, 3, 2], 'card colour counts: ' . json_encode(array_column($cards, 'colourCount')));

    // 4. The yarn card tab (KitCatalogReader::patternsForYarn) on a fake connection.
    $recipe = static fn (string $key, string $id) => ['id' => $id, 'pattern_key' => $key, 'recipe_key' => $key . '-s', 'revision' => 1,
        'size_key' => 's', 'size_label' => 'S', 'pattern_product_id' => $pid];
    $role = static fn (string $recipeId, string $key) => ['id' => md5($recipeId . $key), 'recipe_id' => $recipeId, 'role_key' => $key,
        'kind' => 'yarn', 'quantity' => 1, 'optional' => 0, 'needle_mm' => null, 'needle_length_cm' => null];
    $r1 = str_repeat('1', 32);
    $r2 = str_repeat('2', 32);
    $reader = new KitCatalogReader(new Connection([
        'recipes' => [$recipe('alpha', $r1), $recipe('gamma', $r2)],
        'roles' => [$role($r1, 'main'), $role($r1, 'contrast_1'), $role($r2, 'main'), $role($r2, 'contrast_1')],
    ]), $lib);
    $tab = array_column($reader->patternsForYarn($pid), 'colours', 'patternKey');
    $check($tab === ['alpha' => 1, 'gamma' => 2], 'yarn tab colours: ' . json_encode($tab));
    // The /kits/ hand-off: the builder fed by the reader's own list rows on the same connection.
    $listCards = KitListBuilder::build($reader->publishedPatternsForList(), $products, $lib);
    $listColours = array_column($listCards, 'colourCount', 'patternKey');
    $check($listColours === ['alpha' => 1, 'gamma' => 2], '/kits/ colours from the reader rows: ' . json_encode($listColours));

    // 5. The role names the kit page renders: its own set-statements through real Twig.
    $vendor = dirname($root, 4) . '/tests/shopware/pdp_v2_render/autoload_twig.php';
    if (!is_file($vendor)) {
        fwrite(STDERR, "vendored Twig is unavailable\n");
        exit(77);
    }
    require $vendor;
    $twigSource = (string) file_get_contents($root . '/src/Resources/views/storefront/page/kit/index.html.twig');
    preg_match_all('/^\s*(\{% set (roleName|missingName) = .*%\})\s*\n\s*(\{% if \2 starts with .*%\})\s*$/m', $twigSource, $sites, PREG_SET_ORDER);
    $check(\count($sites) === 4, 'four role-name sites in the kit page, found ' . \count($sites));
    $env = new \Twig\Environment(new \Twig\Loader\FilesystemLoader($dir), ['strict_variables' => false, 'cache' => false]);
    $snippets = ['hwKit.role.held' => 'HELD', 'hwKit.role.contrast' => 'Contrast', 'hwKit.role.main' => 'Main'];
    $env->addFilter(new \Twig\TwigFilter('trans', static fn (string $id): string => $snippets[$id] ?? $id));
    foreach ($sites as $i => $site) {
        $var = $site[2];
        $loopVar = $var === 'roleName' ? 'role' : 'missingRole';
        $item = $var === 'roleName' ? '{"key": key}' : 'key';
        file_put_contents($dir . "/site$i.twig", '{% for key in keys %}{% set ' . $loopVar . ' = ' . $item . ' %}' . $site[1] . $site[3] . '{{ ' . $var . ' }};{% endfor %}');
        $tpl = $env->load("site$i.twig");
        $context = [
            'keys' => ['main', 'contrast_1', 'contrast_2'],
            'kit' => ['heldRoles' => ['contrast_1']],
            'hwkInfo' => ['roleLabels' => ['contrast_1' => 'Saved label', 'contrast_2' => 'Saved two']],
        ];
        $usesLabels = str_contains($site[1], 'roleLabels');
        $check($tpl->render($context) === 'Main;HELD;' . ($usesLabels ? 'Saved two' : 'Contrast 2') . ';', "site $i: held named first, over a saved label: " . $tpl->render($context));
        $context['kit'] = [];
        $check($tpl->render($context) === 'Main;' . ($usesLabels ? 'Saved label;Saved two' : 'Contrast 1;Contrast 2') . ';', "site $i: without marks nothing changes: " . $tpl->render($context));
    }

    // 6. The page loader returns its view through apply(): no other path builds it.
    $loader = (string) file_get_contents($root . '/src/Storefront/KitPageLoader.php');
    $check(substr_count($loader, 'return $this->heldTogether->apply($patternKey, [') === 1, 'the kit view goes through KitHeldTogether::apply');

    array_map('unlink', glob($dir . '/*'));
    rmdir($dir);
    if ($failures > 0) {
        exit(1);
    }
    echo "OK\n";
}
