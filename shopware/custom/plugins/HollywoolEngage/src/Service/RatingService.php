<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Weekly club rating read from the daily points ledger: Monday 00:00 through
 * Sunday 23:59:59 in the channel time zone (ISO week). Competition ranking
 * gives tied totals the same rank and skips subsequent ranks; customer names
 * are reduced to initials via customer.repository.
 */
class RatingService
{
    private const TABLE = 'engage_points_day';

    public function __construct(
        private readonly EngageConfig $config,
        private readonly Connection $connection,
        private readonly EntityRepository $customerRepository,
    ) {
    }

    /**
     * Monday and Sunday dates (Y-m-d) of the ISO week containing $now in the
     * configured time zone of the sales channel.
     *
     * @return array{from: string, to: string}
     */
    public function week(\DateTimeImmutable $now, ?string $salesChannelId): array
    {
        $local = $now->setTimezone(new \DateTimeZone($this->config->timeZone($salesChannelId)));
        $noon = $local->setTime(12, 0);
        $dayOfWeek = (int) $noon->format('N');
        $monday = $noon->modify('-' . ($dayOfWeek - 1) . ' days');
        $sunday = $monday->modify('+6 days');

        return [
            'from' => $monday->format('Y-m-d'),
            'to' => $sunday->format('Y-m-d'),
        ];
    }

    /**
     * Weekly rating state for the club member, or disabled state when the flag
     * is off or the customer is empty.
     *
     * @return array{
     *     enabled: bool,
     *     from: string|null,
     *     to: string|null,
     *     top: list<array{rank: int, name: string, points: int, me: bool}>,
     *     me: array{rank: int, points: int}|null,
     *     total: int
     * }
     */
    public function state(?string $customerId, string $salesChannelId, \DateTimeImmutable $now, ?int $limit = null): array
    {
        if (!$this->config->rating($salesChannelId) || $customerId === null || $customerId === '') {
            return [
                'enabled' => false,
                'from' => null,
                'to' => null,
                'top' => [],
                'me' => null,
                'total' => 0,
            ];
        }

        $week = $this->week($now, $salesChannelId);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT `customer_id`, SUM(`points`) AS `total_points`
             FROM `' . self::TABLE . '`
             WHERE `sales_channel_id` = :channel AND `day_date` >= :from AND `day_date` <= :to
             GROUP BY `customer_id`
             HAVING SUM(`points`) > 0
             ORDER BY `total_points` DESC, `customer_id` ASC',
            ['channel' => Uuid::fromHexToBytes($salesChannelId), 'from' => $week['from'], 'to' => $week['to']],
        );

        $entries = [];
        foreach ($rows as $row) {
            $points = (int) ($row['total_points'] ?? 0);
            if ($points <= 0) {
                continue;
            }
            $entries[] = [
                'hex' => strtolower(Uuid::fromBytesToHex((string) $row['customer_id'])),
                'points' => $points,
            ];
        }
        usort($entries, static function (array $a, array $b): int {
            return $b['points'] <=> $a['points'] ?: strcmp($a['hex'], $b['hex']);
        });

        $ranked = [];
        $prevPoints = null;
        $rank = 0;
        $position = 0;
        foreach ($entries as $entry) {
            $position++;
            if ($prevPoints !== $entry['points']) {
                $rank = $position;
                $prevPoints = $entry['points'];
            }
            $ranked[] = [
                'hex' => $entry['hex'],
                'rank' => $rank,
                'points' => $entry['points'],
            ];
        }

        $topLimit = $limit !== null ? min(50, max(1, $limit)) : $this->config->ratingTop($salesChannelId);
        $topSlice = \array_slice($ranked, 0, $topLimit);

        $meHex = strtolower($customerId);
        $me = null;
        foreach ($ranked as $row) {
            if ($row['hex'] === $meHex) {
                $me = ['rank' => $row['rank'], 'points' => $row['points']];
                break;
            }
        }

        $customers = $this->loadCustomers(array_column($topSlice, 'hex'));

        $top = [];
        foreach ($topSlice as $row) {
            $top[] = [
                'rank' => $row['rank'],
                'name' => $this->anonymize($customers[$row['hex']] ?? null),
                'points' => $row['points'],
                'me' => $row['hex'] === $meHex,
            ];
        }

        return [
            'enabled' => true,
            'from' => $week['from'],
            'to' => $week['to'],
            'top' => $top,
            'me' => $me,
            'total' => \count($ranked),
        ];
    }

    /**
     * @param list<string> $hexIds
     * @return array<string, object>
     */
    private function loadCustomers(array $hexIds): array
    {
        if ($hexIds === []) {
            return [];
        }
        $entities = $this->customerRepository->search(new Criteria($hexIds), Context::createDefaultContext())->getEntities();
        $byId = [];
        foreach ($entities as $entity) {
            $byId[strtolower((string) $entity->getId())] = $entity;
        }

        return $byId;
    }

    private function anonymize(?object $customer): string
    {
        if ($customer === null) {
            return 'К';
        }
        $first = trim((string) $customer->getFirstName());
        $last = trim((string) $customer->getLastName());

        return $this->anonymizePart($first) . $this->anonymizePart($last);
    }

    private function anonymizePart(string $part): string
    {
        $letters = (int) preg_match_all('/[\p{Ll}\p{Lu}\p{Lt}\p{Lo}]/u', $part, $matches);
        if ($letters < 2) {
            return 'К.';
        }

        return mb_strtoupper($matches[0][0], 'UTF-8') . '.';
    }
}
