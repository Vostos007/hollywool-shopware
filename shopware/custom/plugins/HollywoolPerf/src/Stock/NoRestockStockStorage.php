<?php declare(strict_types=1);

namespace Hollywool\Perf\Stock;

use Shopware\Core\Content\Product\Stock\AbstractStockStorage;
use Shopware\Core\Content\Product\Stock\StockAlteration;
use Shopware\Core\Content\Product\Stock\StockDataCollection;
use Shopware\Core\Content\Product\Stock\StockLoadRequest;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Dropshipping: owner rule 04.12.2026 forbids stock increases on order changes.
 * Reopening a cancelled order must not deduct the same stock again.
 */
final class NoRestockStockStorage extends AbstractStockStorage implements ResetInterface
{
    /** @var array<string, true> */
    private array $reopenLineItems = [];

    public function __construct(private readonly AbstractStockStorage $inner)
    {
    }

    public function getDecorated(): AbstractStockStorage
    {
        return $this->inner;
    }

    public function load(StockLoadRequest $stockRequest, SalesChannelContext $context): StockDataCollection
    {
        return $this->inner->load($stockRequest, $context);
    }

    /** @param list<string> $lineItemIds */
    public function skipReopenLineItems(array $lineItemIds): void
    {
        foreach ($lineItemIds as $id) {
            $this->reopenLineItems[$id] = true;
        }
    }

    public function reset(): void
    {
        $this->reopenLineItems = [];
    }

    /** @param list<StockAlteration> $changes */
    public function alter(array $changes, Context $context): void
    {
        $filtered = [];
        foreach ($changes as $change) {
            if ($change->quantityDelta() >= 0) {
                continue;
            }
            if (isset($this->reopenLineItems[$change->lineItemId])) {
                unset($this->reopenLineItems[$change->lineItemId]);
                continue;
            }
            $filtered[] = $change;
        }
        $this->inner->alter($filtered, $context);
    }

    /** @param list<string> $productIds */
    public function index(array $productIds, Context $context): void
    {
        $this->inner->index($productIds, $context);
    }
}
