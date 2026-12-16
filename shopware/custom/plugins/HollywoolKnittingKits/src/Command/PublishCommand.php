<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Command;

use Doctrine\DBAL\Connection;
use Hollywool\KnittingKits\Kit\DraftReadiness;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Publishes a reviewed draft: only when nothing is left to guess (DraftReadiness). */
#[AsCommand(name: 'hollywool:kit:publish', description: 'Publish a kit recipe that is complete')]
final class PublishCommand extends Command
{
    public function __construct(private readonly Connection $connection, private readonly DraftReadiness $readiness)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('recipe', InputArgument::REQUIRED, 'Recipe key');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $key = (string) $input->getArgument('recipe');

        /** @var int $status */
        $status = $this->connection->transactional(function (Connection $conn) use ($key, $output): int {
            $recipeId = $conn->fetchOne(
                'SELECT LOWER(HEX(id)) FROM hollywool_kit_recipe WHERE recipe_key = :k LIMIT 1 FOR UPDATE',
                ['k' => $key],
            );
            if (!\is_string($recipeId)) {
                $output->writeln('<error>recipe_not_found</error>');

                return Command::FAILURE;
            }
            /** @var list<array<string, mixed>> $rows */
            $rows = $conn->fetchAllAssociative(
                'SELECT r.role_key, r.kind, r.quantity, r.optional, r.needle_mm,
                        (SELECT COUNT(*) FROM hollywool_kit_recipe_role_option o WHERE o.role_id = r.id) AS option_count
                 FROM hollywool_kit_recipe_role r WHERE r.recipe_id = UNHEX(:id)',
                ['id' => $recipeId],
            );
            $problems = $this->readiness->problems(array_map(static fn (array $r): array => [
                'key' => (string) $r['role_key'],
                'kind' => (string) $r['kind'],
                'quantity' => (int) $r['quantity'],
                'optional' => (int) $r['optional'] === 1,
                'needleMm' => $r['needle_mm'] !== null ? (float) $r['needle_mm'] : null,
                'optionCount' => (int) $r['option_count'],
            ], $rows));
            if ($problems !== []) {
                $output->writeln('<error>not_ready: ' . implode(', ', $problems) . '</error>');

                return Command::FAILURE;
            }
            $conn->executeStatement(
                'UPDATE hollywool_kit_recipe SET active = 1, revision = revision + 1, updated_at = UTC_TIMESTAMP(3) WHERE id = UNHEX(:id)',
                ['id' => $recipeId],
            );
            $output->writeln('published');

            return Command::SUCCESS;
        });

        return $status;
    }
}
