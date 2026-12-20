<?php declare(strict_types=1);

/**
 * KitTypes: `?type=` of /kits/ keeps only kits whose PDF sits in that Patterns sub-category;
 * unknown types show everything; counts skip empty types. Run: php this file
 */

use Hollywool\KnittingKits\Kit\KitTypes;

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
    if (str_starts_with($class, $prefix)) {
        $file = $root . '/src/' . str_replace('\\', '/', substr($class, \strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

final class FakePdf
{
    /** @param ?list<string> $ids */
    public function __construct(private readonly ?array $ids)
    {
    }

    /** @return ?list<string> */
    public function getCategoryIds(): ?array
    {
        return $this->ids;
    }
}

$socks = KitTypes::CATEGORY_BY_SLUG['socks'];
$hats = KitTypes::CATEGORY_BY_SLUG['hats'];
$items = [
    ['patternKey' => 'a', 'pattern' => new FakePdf([$socks, 'other'])],
    ['patternKey' => 'b', 'pattern' => new FakePdf([$hats])],
    ['patternKey' => 'c', 'pattern' => new FakePdf(null)],
    ['patternKey' => 'd', 'pattern' => new FakePdf([$socks])],
];

check(KitTypes::slug('socks') === 'socks', 'known slug accepted');
check(KitTypes::slug('bags') === null && KitTypes::slug(['socks']) === null && KitTypes::slug(null) === null, 'unknown or non-string slug ignored');
check(array_column(KitTypes::filter($items, 'socks'), 'patternKey') === ['a', 'd'], 'socks keeps only socks, in order');
check(array_column(KitTypes::filter($items, null), 'patternKey') === ['a', 'b', 'c', 'd'], 'no type keeps all');
check(KitTypes::filter($items, 'sweaters') === [], 'type without kits is empty');
check(KitTypes::counts($items) === ['socks' => 2, 'hats' => 1], 'counts skip empty types and keep menu order');
// Owner 19.12: the kit page words its size hint by the pattern's garment type.
check(KitTypes::typeOf(new FakePdf([$hats])) === 'hats', 'typeOf: a hat pattern is a hat');
check(KitTypes::typeOf(new FakePdf(['other', $socks])) === 'socks', 'typeOf: any position in the ids');
check(KitTypes::typeOf(new FakePdf(['other'])) === null && KitTypes::typeOf(new FakePdf(null)) === null && KitTypes::typeOf(null) === null, 'typeOf: no section, no ids or no product is null');

if ($failures !== []) {
    exit(1);
}
echo "OK KitTypes\n";
