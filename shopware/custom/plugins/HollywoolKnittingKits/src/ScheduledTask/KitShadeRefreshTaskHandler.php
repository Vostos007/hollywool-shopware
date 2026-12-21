<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\ScheduledTask;

use Hollywool\KnittingKits\Kit\KitShadeRefresher;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(handles: KitShadeRefreshTask::class)]
final class KitShadeRefreshTaskHandler extends ScheduledTaskHandler
{
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        LoggerInterface $exceptionLogger,
        private readonly KitShadeRefresher $refresher,
    ) {
        parent::__construct($scheduledTaskRepository, $exceptionLogger);
    }

    public static function getHandledMessages(): iterable
    {
        return [KitShadeRefreshTask::class];
    }

    public function run(): void
    {
        // Per-recipe failures are caught and logged inside the refresher; a total
        // failure propagates to the exception logger and the task reschedules.
        $this->refresher->refresh(true);
    }
}
