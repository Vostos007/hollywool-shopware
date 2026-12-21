<?php declare(strict_types=1);

namespace Hollywool\Engage\Command;

use Doctrine\DBAL\Connection;
use Hollywool\Engage\Award\PromotionPrizeIssuer;
use Hollywool\Engage\Service\EngageConfig;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\PrefixFilter;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Lists the personal promotion prizes the calendar issued to one customer, with an
 * explicit --apply that switches exactly the selected promotions off. The selection
 * runs on the server with two filters (the customer in personaCustomers and the name
 * prefix of the issuer) and both checks repeat in memory as the second guard. The
 * creation window compares moments, not local time strings: both edges are parsed in
 * the time zone of --channel (the global setting when the option is missing), become
 * UTC moments and compare against the stored created_at by timestamp, from and to
 * inclusive. During a clock change an ambiguous local time parses the way PHP
 * resolves it (the second occurrence); before the list the command prints the zone
 * and the window in UTC, so the chosen moments are visible. --prize narrows the
 * selection to the promotions of one prize id; the id compares literally, an
 * underscore is no wildcard. Everything else in the promotion table stays
 * untouched; without --apply this is a read only view.
 */
#[AsCommand(name: 'engage:prize-rollback', description: 'List or switch off the calendar promotion prizes of one customer')]
final class EngagePrizeRollbackCommand extends Command
{
    public function __construct(
        private readonly EntityRepository $promotions,
        private readonly EngageConfig $config,
        private readonly Connection $connection,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('customer', null, InputOption::VALUE_REQUIRED, 'customer id, 32 hex characters');
        $this->addOption('from', null, InputOption::VALUE_REQUIRED, 'window start, Y-m-d H:i:s in the channel time zone');
        $this->addOption('to', null, InputOption::VALUE_REQUIRED, 'window end, Y-m-d H:i:s in the channel time zone');
        $this->addOption('channel', null, InputOption::VALUE_REQUIRED, 'sales channel id whose time zone the window uses');
        $this->addOption('prize', null, InputOption::VALUE_REQUIRED, 'prize id: lowercase latin letters, digits and underscores, up to 16 characters');
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'switch the selected promotions off');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $customerId = strtolower((string) $input->getOption('customer'));
        if (!preg_match('/^[0-9a-f]{32}$/D', $customerId)) {
            $output->writeln('<error>customer must be 32 hex characters</error>');

            return self::FAILURE;
        }
        $prizeId = (string) $input->getOption('prize');
        if ($prizeId !== '' && !preg_match('/^[a-z0-9_]{1,16}$/D', $prizeId)) {
            $output->writeln('<error>prize must be lowercase latin letters, digits and underscores, up to 16 characters</error>');

            return self::FAILURE;
        }
        $channel = strtolower((string) $input->getOption('channel'));
        if ($channel !== '' && !preg_match('/^[0-9a-f]{32}$/D', $channel)) {
            $output->writeln('<error>channel must be 32 hex characters</error>');

            return self::FAILURE;
        }
        $zone = new \DateTimeZone($this->config->timeZone($channel === '' ? null : $channel));
        $from = $this->windowPoint((string) $input->getOption('from'), $zone);
        $to = $this->windowPoint((string) $input->getOption('to'), $zone);
        if ($from === null || $to === null) {
            $output->writeln('<error>from and to must be Y-m-d H:i:s in the channel time zone</error>');

            return self::FAILURE;
        }
        if ($from->getTimestamp() > $to->getTimestamp()) {
            $output->writeln('<error>the window runs backwards (from is after to)</error>');

            return self::FAILURE;
        }
        $utc = new \DateTimeZone('UTC');
        $output->writeln(\sprintf(
            'zone %s, window in UTC: from %s to %s',
            $zone->getName(),
            $from->setTimezone($utc)->format('Y-m-d H:i:s'),
            $to->setTimezone($utc)->format('Y-m-d H:i:s'),
        ));

        $context = Context::createCLIContext();
        $criteria = new Criteria();
        $criteria->addAssociation('personaCustomers');
        $criteria->addFilter(new EqualsFilter('personaCustomers.id', $customerId));
        $criteria->addFilter(new PrefixFilter('name', PromotionPrizeIssuer::NAME_PREFIX));
        $prizePrefix = $prizeId === ''
            ? PromotionPrizeIssuer::NAME_PREFIX
            : PromotionPrizeIssuer::NAME_PREFIX . $prizeId . ' ';
        $calendarPromotionIds = $this->calendarPromotionIds($customerId);
        $selected = [];
        foreach ($this->promotions->search($criteria, $context) as $entity) {
            if (!isset($calendarPromotionIds[strtolower((string) $entity->getId())])) {
                continue;
            }
            if (!str_starts_with((string) $entity->getName(), $prizePrefix)) {
                continue;
            }
            if (!$this->holdsCustomer($entity, $customerId)) {
                continue;
            }
            $created = $entity->getCreatedAt();
            if ($created === null) {
                continue;
            }
            // created_at is stored in UTC; the window edges are zone parsed moments,
            // so the compare runs on timestamps, never on local time strings (from
            // and to inclusive; a creation inside the boundary second counts as on
            // the boundary).
            if ($created->getTimestamp() < $from->getTimestamp() || $created->getTimestamp() > $to->getTimestamp()) {
                continue;
            }
            $selected[] = $entity;
        }

        foreach ($selected as $entity) {
            $output->writeln(\sprintf(
                '%s | %s | %s | %s',
                $entity->getId(),
                (string) $entity->getName(),
                $entity->getCreatedAt()->format('Y-m-d H:i:s'),
                $entity->isActive() ? 'active' : 'inactive',
            ));
        }
        $output->writeln((string) \count($selected));

        if ($input->getOption('apply') && $selected !== []) {
            $this->promotions->update(array_map(
                static fn (object $entity): array => ['id' => $entity->getId(), 'active' => false],
                $selected,
            ), $context);
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, true>
     */
    private function calendarPromotionIds(string $customerId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT `prize_key` FROM `engage_calendar_opening`
             WHERE `customer_id` = :c AND `prize_type` = \'promotion\' AND `prize_key` IS NOT NULL',
            ['c' => Uuid::fromHexToBytes($customerId)],
        );
        $ids = [];
        foreach ($rows as $row) {
            $parts = explode(':', (string) $row['prize_key'], 3);
            if (\count($parts) === 3 && $parts[2] !== '') {
                $ids[strtolower($parts[2])] = true;
            }
        }

        return $ids;
    }

    private function windowPoint(string $value, \DateTimeZone $zone): ?\DateTimeImmutable
    {
        $point = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value, $zone);
        if ($point === false || $point->format('Y-m-d H:i:s') !== $value) {
            return null;
        }

        return $point;
    }

    private function holdsCustomer(object $entity, string $customerId): bool
    {
        foreach ($entity->getPersonaCustomers() ?? [] as $persona) {
            if ($persona->getId() === $customerId) {
                return true;
            }
        }

        return false;
    }
}
