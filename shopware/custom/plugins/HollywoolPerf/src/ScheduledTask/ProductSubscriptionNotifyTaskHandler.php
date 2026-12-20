<?php declare(strict_types=1);

namespace Hollywool\Perf\ScheduledTask;

use Hollywool\Perf\Service\ProductSubscriptionService;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(handles: ProductSubscriptionNotifyTask::class)]
class ProductSubscriptionNotifyTaskHandler extends ScheduledTaskHandler
{
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        LoggerInterface $exceptionLogger,
        private readonly ProductSubscriptionService $subscriptionService
    ) {
        parent::__construct($scheduledTaskRepository, $exceptionLogger);
    }

    public function run(): void
    {
        $result = $this->subscriptionService->notifyRestocked([], Context::createCLIContext());
        if ($result['failed'] > 0) {
            throw new \RuntimeException(sprintf('%d restock notification(s) failed', $result['failed']));
        }
    }
}
