<?php declare(strict_types=1);

namespace Hollywool\Engage\Command;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Staff view over the physical wheel prizes: the unprocessed rows inside the day
 * window, one line per prize with the day, the customer id, the label and the
 * customer address. With --done one prize is marked processed; the command changes
 * nothing else.
 */
#[AsCommand(name: 'engage:prizes:list', description: 'List the wheel physical prizes that wait for processing')]
final class EngagePrizesListCommand extends Command
{
    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'window length in days, a whole number from 1', '30');
        $this->addOption('done', null, InputOption::VALUE_REQUIRED, 'mark one prize processed: customer hex id and day, id:Y-m-d');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $done = (string) $input->getOption('done');
        if ($done !== '') {
            return $this->markDone($done, $output);
        }
        $days = (string) $input->getOption('days');
        if (!ctype_digit($days) || (int) $days < 1) {
            $output->writeln('<error>days must be a whole number from 1</error>');

            return self::FAILURE;
        }
        $since = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-' . (int) $days . ' days')
            ->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT `s`.`day_date`, `s`.`customer_id`, `s`.`prize_key`, `c`.`email`
             FROM `engage_wheel_spin` `s`
             INNER JOIN `customer` `c` ON `c`.`id` = `s`.`customer_id`
             WHERE `s`.`prize_type` = \'physical\' AND `s`.`processed_at` IS NULL AND `s`.`created_at` >= :since
             ORDER BY `s`.`day_date`, `s`.`customer_id`',
            ['since' => $since],
        );
        foreach ($rows as $row) {
            $output->writeln(\sprintf(
                '%s | %s | %s | %s',
                (string) $row['day_date'],
                bin2hex((string) $row['customer_id']),
                self::label((string) $row['prize_key']),
                (string) $row['email'],
            ));
        }
        $output->writeln((string) \count($rows));

        return self::SUCCESS;
    }

    private function markDone(string $done, OutputInterface $output): int
    {
        $parts = explode(':', $done);
        $day = \count($parts) === 2 ? \DateTimeImmutable::createFromFormat('Y-m-d', $parts[1]) : false;
        if (\count($parts) !== 2
            || !is_string($parts[0])
            || !preg_match('/^[0-9a-f]{32}$/', $parts[0])
            || $day === false
            || $day->format('Y-m-d') !== $parts[1]
        ) {
            $output->writeln('<error>done must be a customer hex id and a day, id:Y-m-d</error>');

            return self::FAILURE;
        }
        $affected = $this->connection->executeStatement(
            'UPDATE `engage_wheel_spin`
             SET `processed_at` = :n, `updated_at` = :n
             WHERE `customer_id` = :c AND `day_date` = :d AND `prize_type` = \'physical\' AND `processed_at` IS NULL',
            [
                'c' => Uuid::fromHexToBytes($parts[0]),
                'd' => $parts[1],
                'n' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            ],
        );
        if ($affected !== 1) {
            $output->writeln('nothing to mark');

            return self::FAILURE;
        }
        $output->writeln('done ' . $parts[0] . ' ' . $parts[1]);

        return self::SUCCESS;
    }

    private static function label(string $prizeKey): string
    {
        return str_starts_with($prizeKey, 'physical:') ? substr($prizeKey, \strlen('physical:')) : $prizeKey;
    }
}
