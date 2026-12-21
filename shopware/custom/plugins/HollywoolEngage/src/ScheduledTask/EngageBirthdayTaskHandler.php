<?php declare(strict_types=1);

namespace Hollywool\Engage\ScheduledTask;

use Hollywool\Engage\Service\TaskService;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(handles: EngageBirthdayTask::class)]
final class EngageBirthdayTaskHandler extends ScheduledTaskHandler
{
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        LoggerInterface $exceptionLogger,
        private readonly TaskService $tasks,
    ) {
        parent::__construct($scheduledTaskRepository, $exceptionLogger);
    }

    public static function getHandledMessages(): iterable
    {
        return [EngageBirthdayTask::class];
    }

    public function run(): void
    {
        $this->tasks->recordBirthdays(Context::createCLIContext(), new \DateTimeImmutable());
    }
}
