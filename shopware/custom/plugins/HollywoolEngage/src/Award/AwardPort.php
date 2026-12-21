<?php declare(strict_types=1);

namespace Hollywool\Engage\Award;

use Shopware\Core\Framework\Context;

/**
 * The whole contract between the engage engine and the points journal: award and
 * get a yes/no back. The engine knows only this port — the closed adapter (slice С3)
 * implements it against the loyalty plugin, which nothing here may name.
 *
 * The contract:
 * 1. The method returns true when the award went through and false on any business
 *    refusal: points switched off for the channel, a deleted customer or a guest,
 *    the retry key already in the journal.
 * 2. An exception means an infrastructure failure, not a refusal. The caller does
 *    not catch it: its transaction rolls back entirely, the customer receives an
 *    error response and may retry.
 * 3. The method is idempotent by the triple (customer, action, reference): a second
 *    call with the same triple returns false and writes nothing.
 * 4. The caller may call the method again after a rollback caused by a mutual lock:
 *    the effects of the first call went away with the transaction.
 */
interface AwardPort
{
    public function award(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, Context $context, array $payload = []): bool;
}
