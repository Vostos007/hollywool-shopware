<?php declare(strict_types=1);

// Round 4: "in stock" is Shopware's `available` flag (minimum purchase, closeout), not stock > 0.
require_once __DIR__ . '/../../src/Service/RestockAnalogs.php';

use Hollywool\Projects\Service\RestockAnalogs;

$failures = [];
$check = static function (string $name, bool $ok) use (&$failures): void {
    if (!$ok) {
        $failures[] = $name;
    }
};

$entity = static fn (string $id, int $stock, ?bool $available) => new class($id, $stock, $available) {
    public function __construct(public string $id, private int $stock, private ?bool $available)
    {
    }

    public function getAvailableStock(): int
    {
        return $this->stock;
    }

    public function getAvailable(): ?bool
    {
        return $this->available;
    }
};

// Stock 1, minimum purchase 2, closeout: Shopware stores available = false.
$unbuyable = $entity('p', 1, false);
$check('stock 1, min 2, closeout: not sellable', RestockAnalogs::sellable($unbuyable) === false);
$check('stock 1, min 2, closeout: not shown', RestockAnalogs::pick(['p'], ['p' => $unbuyable]) === []);
$buyable = $entity('q', 5, true);
$check('available: shown', RestockAnalogs::pick(['q'], ['q' => $buyable]) === [$buyable]);
$check('no flag yet: falls back to stock', RestockAnalogs::sellable($entity('r', 3, null)) && !RestockAnalogs::sellable($entity('s', 0, null)));

if ($failures !== []) {
    fwrite(STDERR, 'FAILED: ' . implode(', ', $failures) . "\n");
    exit(1);
}
echo "ok\n";
