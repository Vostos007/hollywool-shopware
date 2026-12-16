<?php declare(strict_types=1);

namespace Hollywool\Perf\ScheduledTask;

use Hollywool\Perf\Service\RavelryService;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(handles: RavelrySyncTask::class)]
class RavelrySyncTaskHandler extends ScheduledTaskHandler
{
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        LoggerInterface $exceptionLogger,
        private readonly RavelryService $ravelryService
    ) {
        parent::__construct($scheduledTaskRepository, $exceptionLogger);
    }

    public function run(): void
    {
        // Executes Ravelry custom fields sync
        $result = $this->ravelryService->syncRavelryCustomFields([], Context::createCLIContext());
        if ($result['failed'] > 0) {
            throw new \RuntimeException(sprintf('%d Ravelry sync item(s) failed', $result['failed']));
        }
    }
}
