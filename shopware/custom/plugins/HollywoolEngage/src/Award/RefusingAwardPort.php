<?php declare(strict_types=1);

namespace Hollywool\Engage\Award;

use Shopware\Core\Framework\Context;

/**
 * Seed implementation: awarding is off until the closed adapter is plugged in —
 * refuses every action and writes nothing anywhere.
 */
final class RefusingAwardPort implements AwardPort
{
    public function award(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, Context $context, array $payload = []): bool
    {
        return false;
    }
}
