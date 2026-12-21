<?php declare(strict_types=1);

namespace Hollywool\Engage\Award;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Checkout\Promotion\Util\PromotionCodeService;

/**
 * Issues the code sector prize: one individual code of a promotion the owner
 * created in the administration with an individual code pattern. The promotion must
 * be found, active and carry individual codes, the code is generated once with the
 * codes already handed out as the blacklist. The spin row owns the customer and
 * the code row reference; the code itself lives on the promotion. Its payload stays
 * empty so the cart can redeem it.
 */
final class CodePrizeIssuer
{
    public function __construct(
        private readonly EntityRepository $promotions,
        private readonly EntityRepository $individualCodes,
        private readonly PromotionCodeService $codeFactory,
        private readonly Connection $connection,
    ) {
    }

    /**
     * Generates and stores one individual code. The row id is set here, so the
     * wheel can point at this exact row later; the answer carries the row id and
     * the code. Any unusable promotion throws, the caller turns it into a refusal.
     *
     * @return array{id: string, code: string}
     *
     * @throws \RuntimeException
     */
    public function issue(string $customerId, string $promotionId, string $reference, Context $context): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('id', $promotionId));
        $promotion = null;
        foreach ($this->promotions->search($criteria, $context) as $entity) {
            $promotion = $entity;
        }
        if ($promotion === null || !$promotion->isActive()) {
            throw new \RuntimeException('the promotion for the code prize is missing or inactive');
        }
        if (!$promotion->isUseCodes()) {
            throw new \RuntimeException('the promotion does not accept codes');
        }
        if (!$promotion->isUseIndividualCodes()) {
            throw new \RuntimeException('the promotion does not use individual codes');
        }
        $pattern = (string) $promotion->getIndividualCodePattern();
        if ($pattern === '') {
            throw new \RuntimeException('the promotion has no individual code pattern');
        }
        $blacklist = $this->connection->fetchFirstColumn(
            'SELECT `code` FROM `promotion_individual_code` WHERE `promotion_id` = :p',
            ['p' => Uuid::fromHexToBytes($promotionId)],
        );
        $generated = array_values($this->codeFactory->generateIndividualCodes($pattern, 1, $blacklist));
        $code = (string) ($generated[0] ?? '');
        if ($code === '') {
            throw new \RuntimeException('the code factory produced no code');
        }
        $codeRowId = Uuid::randomHex();
        $this->individualCodes->create([[
            'id' => $codeRowId,
            'promotionId' => $promotionId,
            'code' => $code,
        ]], $context);

        return ['id' => $codeRowId, 'code' => $code];
    }

    /**
     * Reads a code only through the customer's stored spin reference. A missing
     * owned spin or a deleted code row answers null.
     */
    public function codeOf(string $prizeKey, string $customerId, Context $context): ?string
    {
        if (!preg_match('/^code:[0-9a-f]{32}:([0-9a-f]{32})$/', $prizeKey, $parts)) {
            return null;
        }
        $owned = $this->connection->fetchOne(
            'SELECT 1 FROM `engage_wheel_spin` WHERE `customer_id` = :c AND `prize_key` = :prizeKey LIMIT 1',
            ['c' => Uuid::fromHexToBytes($customerId), 'prizeKey' => $prizeKey],
        );
        if (!$owned) {
            return null;
        }
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('id', $parts[1]));
        $row = null;
        foreach ($this->individualCodes->search($criteria, $context) as $entity) {
            $row = $entity;
        }
        if ($row === null) {
            return null;
        }
        return (string) $row->getCode();
    }
}
