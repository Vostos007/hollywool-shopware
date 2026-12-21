<?php declare(strict_types=1);

namespace Hollywool\Engage\Subscriber;

use Hollywool\Engage\Service\TaskService;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Event\OrderStateMachineStateChangeEvent;
use Shopware\Core\Content\Product\SalesChannel\Review\Event\ReviewFormEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Progress source for two club tasks: the paid order transition and the sent review.
 * The newsletter completion is not event driven any more: the subscription event does
 * not know the customer, the club page reads the subscription itself. Every handler
 * only pulls the identifiers out of the event and hands them to the task service. A
 * failure inside a handler is logged as a warning and never breaks checkout or review
 * (lesson L424). The paid order's customer comes from the order snapshot: the event's
 * own customer helper throws for a deleted customer, so it stays unused, and an order
 * of a guest is recorded like in the loyalty plugin.
 */
class TaskEventSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly TaskService $tasks,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'state_enter.order_transaction.state.paid' => 'onOrderPaid',
            ReviewFormEvent::EVENT_NAME => 'onReview',
        ];
    }

    public function onOrderPaid(OrderStateMachineStateChangeEvent $event): void
    {
        $orderCustomerId = null;
        try {
            $orderCustomerId = $event->getOrder()->getOrderCustomer()?->getCustomerId();
            if ($orderCustomerId === null || $orderCustomerId === '') {
                return;
            }
            $this->tasks->record($event->getOrder()->getSalesChannelId(), $orderCustomerId, 'order_paid', 'once', new \DateTimeImmutable());
        } catch (\Throwable $error) {
            $this->warn('order_paid', $orderCustomerId, $error);
        }
    }

    public function onReview(ReviewFormEvent $event): void
    {
        $reviewCustomerId = null;
        try {
            $reviewCustomerId = $event->getCustomerId();
            if ($reviewCustomerId === '') {
                return;
            }
            $this->tasks->record($event->getSalesChannelId(), $reviewCustomerId, 'review', 'once', new \DateTimeImmutable());
        } catch (\Throwable $error) {
            $this->warn('review', $reviewCustomerId, $error);
        }
    }

    private function warn(string $taskKey, ?string $customerId, \Throwable $error): void
    {
        $this->logger->warning('engage task listener skipped a completion', ['task' => $taskKey, 'customer' => $customerId, 'error' => $error->getMessage()]);
    }
}
