<?php declare(strict_types=1);

namespace Hollywool\Perf\Stock;

use Doctrine\DBAL\Connection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\Event\StateMachineTransitionEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class ReopenStockSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly Connection $connection,
        private readonly NoRestockStockStorage $storage,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [StateMachineTransitionEvent::class => [['beforeTransition', 100], ['afterTransition', -100]]];
    }

    public function beforeTransition(StateMachineTransitionEvent $event): void
    {
        if (!$this->isReopen($event)) {
            return;
        }

        $ids = $this->connection->fetchFirstColumn(
            'SELECT id FROM order_line_item WHERE type = :type AND order_id = :id AND version_id = :version',
            [
                'id' => Uuid::fromHexToBytes($event->getEntityId()),
                'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                'type' => LineItem::PRODUCT_LINE_ITEM_TYPE,
            ],
        );
        $this->storage->skipReopenLineItems($ids);
    }

    public function afterTransition(StateMachineTransitionEvent $event): void
    {
        if ($this->isReopen($event)) {
            $this->storage->reset();
        }
    }

    private function isReopen(StateMachineTransitionEvent $event): bool
    {
        return $event->getEntityName() === 'order'
            && $event->getContext()->getVersionId() === Defaults::LIVE_VERSION
            && $event->getFromPlace()->getTechnicalName() === OrderStates::STATE_CANCELLED;
    }
}
