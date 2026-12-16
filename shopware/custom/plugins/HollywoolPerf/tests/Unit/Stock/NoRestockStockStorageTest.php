<?php declare(strict_types=1);

namespace Hollywool\Perf\Test\Unit\Stock;

use Hollywool\Perf\Stock\NoRestockStockStorage;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Stock\AbstractStockStorage;
use Shopware\Core\Content\Product\Stock\StockAlteration;
use Shopware\Core\Content\Product\Stock\StockDataCollection;
use Shopware\Core\Content\Product\Stock\StockLoadRequest;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

final class NoRestockStockStorageTest extends TestCase
{
    public function test_filters_returns_but_keeps_sales_and_list_order(): void
    {
        $inner = new RecordingStockStorage();
        $storage = new NoRestockStockStorage($inner);
        $context = Context::createDefaultContext();
        $cancel = new StockAlteration('line1', 'product1', 3, 0);
        $sale = new StockAlteration('line2', 'product2', 0, 3);
        $unchanged = new StockAlteration('line3', 'product3', 2, 2);
        $secondSale = new StockAlteration('line4', 'product4', 1, 2);

        $storage->alter([$cancel], $context);
        self::assertSame([], $inner->changes);
        $storage->alter([$sale], $context);
        self::assertSame([$sale], $inner->changes);
        $storage->alter([$cancel, $sale, $unchanged, $secondSale], $context);
        self::assertSame([$sale, $secondSale], $inner->changes);
        self::assertSame($context, $inner->context);
    }

    public function test_reopen_marks_are_scoped_and_consumed_once(): void
    {
        $inner = new RecordingStockStorage();
        $storage = new NoRestockStockStorage($inner);
        $context = Context::createDefaultContext();
        $reopen = new StockAlteration('reopen', 'product1', 0, 3);
        $sale = new StockAlteration('sale', 'product2', 0, 1);

        $storage->skipReopenLineItems(['reopen']);
        $storage->alter([$reopen, $sale], $context);
        self::assertSame([$sale], $inner->changes);
        $storage->alter([$reopen], $context);
        self::assertSame([$reopen], $inner->changes);
    }

    public function test_reset_clears_unconsumed_marks(): void
    {
        $inner = new RecordingStockStorage();
        $storage = new NoRestockStockStorage($inner);
        $sale = new StockAlteration('line', 'product', 0, 1);
        $storage->skipReopenLineItems(['line']);
        $storage->reset();
        $storage->alter([$sale], Context::createDefaultContext());
        self::assertSame([$sale], $inner->changes);
    }

    public function test_load_index_and_decorated_are_passed_through(): void
    {
        $inner = new RecordingStockStorage();
        $storage = new NoRestockStockStorage($inner);
        $context = Context::createDefaultContext();
        $salesContext = (new \ReflectionClass(SalesChannelContext::class))->newInstanceWithoutConstructor();
        $request = new StockLoadRequest(['product1']);

        self::assertSame($inner, $storage->getDecorated());
        self::assertSame($inner->data, $storage->load($request, $salesContext));
        self::assertSame([$request, $salesContext], $inner->loadArgs);
        $storage->index(['product1'], $context);
        self::assertSame([['product1'], $context], $inner->indexArgs);
    }
}

final class RecordingStockStorage extends AbstractStockStorage
{
    public array $changes = [];
    public ?Context $context = null;
    public array $loadArgs = [];
    public array $indexArgs = [];
    public StockDataCollection $data;

    public function __construct()
    {
        $this->data = new StockDataCollection([]);
    }

    public function getDecorated(): AbstractStockStorage
    {
        throw new \LogicException('No inner storage');
    }

    public function load(StockLoadRequest $stockRequest, SalesChannelContext $context): StockDataCollection
    {
        $this->loadArgs = [$stockRequest, $context];

        return $this->data;
    }

    public function alter(array $changes, Context $context): void
    {
        $this->changes = $changes;
        $this->context = $context;
    }

    public function index(array $productIds, Context $context): void
    {
        $this->indexArgs = [$productIds, $context];
    }
}
