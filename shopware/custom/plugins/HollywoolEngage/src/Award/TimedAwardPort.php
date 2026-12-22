<?php declare(strict_types=1);

namespace Hollywool\Engage\Award;

use Shopware\Core\Framework\Context;

/**
 * An AwardPort whose award accepts the caller's moment: the one clock of the
 * awarding request. Month and day keys of every ledger on the chain (points,
 * budget, streak) are computed from this moment, so a check and its write can
 * never land in different months at a midnight boundary. award() without a
 * moment stays in the base contract; a decorator that supports the timed call
 * captures its own now() once there and delegates to awardAt().
 */
interface TimedAwardPort extends AwardPort
{
    public function awardAt(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, Context $context, \DateTimeImmutable $moment, array $payload = []): bool;
}
