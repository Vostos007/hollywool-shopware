<?php declare(strict_types=1);

namespace Hollywool\Engage\Award;

use Doctrine\DBAL\Connection;
use Hollywool\Engage\Service\BudgetCapService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableTransaction;

/**
 * Decorator that enforces the club point budget caps atomically with the award:
 * the remaining allowance is read under lock in the same transaction that writes
 * the award, so two parallel awards cannot both slip past the cap, and a rollback
 * reverts the award and the monthly counter together. A channel without caps is a
 * pure pass-through: no extra SQL, the inner port decides as before. A blocked or
 * fully consumed cap refuses (false) without calling the inner port — a business
 * refusal in the AwardPort contract, not an exception.
 */
final class BudgetCapAwardPort implements TimedAwardPort
{
    private readonly \Closure $now;

    public function __construct(
        private readonly AwardPort $inner,
        private readonly BudgetCapService $caps,
        private readonly Connection $connection,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
    }

    public function award(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, Context $context, array $payload = []): bool
    {
        return $this->awardAt($customerId, $actionKey, $referenceId, $points, $salesChannelId, $context, ($this->now)(), $payload);
    }

    public function awardAt(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, Context $context, \DateTimeImmutable $moment, array $payload = []): bool
    {
        if ($points <= 0 || !$this->caps->hasAnyCap($salesChannelId)) {
            return $this->inner instanceof TimedAwardPort
                ? $this->inner->awardAt($customerId, $actionKey, $referenceId, $points, $salesChannelId, $context, $moment, $payload)
                : $this->inner->award($customerId, $actionKey, $referenceId, $points, $salesChannelId, $context, $payload);
        }

        $run = fn (): bool => $this->awardInsideTransaction($customerId, $actionKey, $referenceId, $points, $salesChannelId, $context, $payload, $moment);

        // Inside the caller's transaction the cap reads lock against the same
        // writes; alone, the port opens its own transaction.
        if ($this->connection->isTransactionActive()) {
            return $run();
        }

        return (bool) RetryableTransaction::retryable($this->connection, $run);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function awardInsideTransaction(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, Context $context, array $payload, \DateTimeImmutable $moment): bool
    {
        $remaining = $this->caps->remainingForAward($customerId, $salesChannelId, $points, $moment);
        if ($remaining !== null && $remaining < $points) {
            return false;
        }
        $awarded = $this->inner instanceof TimedAwardPort
            ? $this->inner->awardAt($customerId, $actionKey, $referenceId, $points, $salesChannelId, $context, $moment, $payload)
            : $this->inner->award($customerId, $actionKey, $referenceId, $points, $salesChannelId, $context, $payload);
        if ($awarded) {
            $this->caps->recordClubAward($salesChannelId, $points, $moment);
        }

        return $awarded;
    }
}
