<?php declare(strict_types=1);

namespace Hollywool\Engage\Award;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Issues a calendar promotion prize: one personal Shopware promotion that is valid
 * for one customer only, discounts the cart, does not combine with other promotions
 * and can be redeemed once. The class depends only on the core and the promotion
 * repository; it knows no loyalty plugin. The name prefix is the rollback contract:
 * the engage:prize-rollback command selects by it.
 *
 * issuePersonal runs inside the calendar's retryable transaction: only database
 * writes are allowed there. A mail, a code issue or any other external call is
 * forbidden inside it, because the retryable closure can run more than once and
 * anything but a database write would repeat with every retry.
 */
final class PromotionPrizeIssuer
{
    public const NAME_PREFIX = 'HW Engage prize ';

    public function __construct(private readonly EntityRepository $promotions)
    {
    }

    /**
     * The prize (type, value, days) travels in its own argument: the six parameters
     * from the order carry the identity and the clock, but not the discount data the
     * payload needs. The create payload carries these core field names: id, name,
     * active, validFrom, validUntil, maxRedemptionsGlobal, maxRedemptionsPerCustomer,
     * priority, exclusive, useCodes, useIndividualCodes, useSetGroups,
     * customerRestriction, preventCombination, salesChannels (salesChannelId,
     * priority), personaCustomers (id) and discounts (scope, type, value,
     * considerAdvancedRules).
     *
     * @param array{type: string, value: float, days: int} $prize
     *
     * @return array{promotionId: string, type: string, value: float, validUntil: string}
     */
    public function issuePersonal(string $customerId, string $salesChannelId, string $prizeId, string $reference, \DateTimeImmutable $now, Context $context, array $prize): array
    {
        $promotionId = Uuid::randomHex();
        $validUntil = $now->modify('+' . $prize['days'] . ' days');
        $this->promotions->create([[
            'id' => $promotionId,
            'name' => self::NAME_PREFIX . $prizeId . ' ' . $now->format('Y-m-d') . ' ' . substr($customerId, 0, 8),
            'active' => true,
            'validFrom' => $now,
            'validUntil' => $validUntil,
            'maxRedemptionsGlobal' => 1,
            'maxRedemptionsPerCustomer' => 1,
            'priority' => 10,
            'exclusive' => false,
            'useCodes' => false,
            'useIndividualCodes' => false,
            'useSetGroups' => false,
            'customerRestriction' => true,
            'preventCombination' => true,
            'salesChannels' => [['salesChannelId' => $salesChannelId, 'priority' => 1]],
            'personaCustomers' => [['id' => $customerId]],
            'discounts' => [[
                'scope' => 'cart',
                'type' => $prize['type'] === 'percent' ? 'percentage' : 'absolute',
                'value' => $prize['value'],
                'considerAdvancedRules' => false,
            ]],
        ]], $context);

        return [
            'promotionId' => $promotionId,
            'type' => $prize['type'],
            'value' => $prize['value'],
            'validUntil' => $validUntil->format('Y-m-d'),
        ];
    }
}
