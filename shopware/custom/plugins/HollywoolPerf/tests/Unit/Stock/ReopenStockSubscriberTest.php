<?php declare(strict_types=1);

namespace Hollywool\Perf\Test\Unit\Stock;

use Doctrine\DBAL\Connection;
use Hollywool\Perf\Stock\NoRestockStockStorage;
use Hollywool\Perf\Stock\ReopenStockSubscriber;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Stock\AbstractStockStorage;
use Shopware\Core\Content\Product\Stock\StockAlteration;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Shopware\Core\System\StateMachine\Event\StateMachineTransitionEvent;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class ReopenStockSubscriberTest extends TestCase
{
    public function test_listener_order_filters_reopen_and_cleans_unused_marks(): void
    {
        $line = random_bytes(16);
        $order = Uuid::randomHex();
        $context = Context::createDefaultContext();
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly(2))->method('fetchFirstColumn')
            ->with(self::stringContains('order_line_item'), [
                'id' => Uuid::fromHexToBytes($order),
                'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                'type' => 'product',
            ])->willReturn([$line]);
        $inner = $this->createMock(AbstractStockStorage::class);
        $storage = new NoRestockStockStorage($inner);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ReopenStockSubscriber($connection, $storage));
        $reopen = new StockAlteration($line, 'product', 0, 3);
        $sale = new StockAlteration('other', 'product', 0, 1);
        $calls = [];
        $inner->method('alter')->willReturnCallback(static function (array $changes) use (&$calls): void { $calls[] = $changes; });
        $dispatcher->addListener(StateMachineTransitionEvent::class, static function () use ($storage, $reopen, $sale, $context): void {
            $storage->alter([$reopen, $sale], $context);
        });
        $event = $this->event('order', $order, 'cancelled', $context);
        $dispatcher->dispatch($event);
        self::assertSame([[$sale]], $calls);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ReopenStockSubscriber($connection, $storage));
        $dispatcher->dispatch($event);
        $storage->alter([$reopen], $context);
        self::assertSame([[$sale], [$reopen]], $calls);
    }

    public function test_other_events_do_not_mark_lines(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('fetchFirstColumn');
        $storage = new NoRestockStockStorage($this->createMock(AbstractStockStorage::class));
        $subscriber = new ReopenStockSubscriber($connection, $storage);
        $context = Context::createDefaultContext();
        $subscriber->beforeTransition($this->event('order_delivery', Uuid::randomHex(), 'cancelled', $context));
        $subscriber->beforeTransition($this->event('order', Uuid::randomHex(), 'open', $context));
        $subscriber->beforeTransition($this->event('order', Uuid::randomHex(), 'cancelled', $context->createWithVersionId(Uuid::randomHex())));
    }

    private function event(string $entity, string $id, string $from, Context $context): StateMachineTransitionEvent
    {
        $state = new StateMachineStateEntity();
        $state->setTechnicalName($from);
        return new StateMachineTransitionEvent($entity, $id, $state, new StateMachineStateEntity(), $context);
    }
}
