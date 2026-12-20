<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Lists kit recipes, read-only: before a new kit page takes a pattern_key, this shows
 * whether another recipe already uses it (the pattern_key index is not unique).
 * One SELECT, no writes, no locks, no transaction: safe to run any time.
 */
#[AsCommand(name: 'hollywool:kit:list', description: 'List kit recipes (read-only)')]
final class ListCommand extends Command
{
    private const COLUMNS = ['recipe_key', 'pattern_key', 'size_key', 'active', 'revision', 'pattern_product_id', 'role_count'];

    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('pattern-key', null, InputOption::VALUE_REQUIRED, 'Exact pattern key to filter by')
            ->addOption('json', null, InputOption::VALUE_NONE, 'JSON output');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $patternKey = $input->getOption('pattern-key');
        if ($patternKey === '') {
            $output->writeln('<error>empty_pattern_key</error>');

            return Command::FAILURE;
        }

        $sql = 'SELECT r.recipe_key, r.pattern_key, r.size_key, r.active, r.revision,
                       LOWER(HEX(r.pattern_product_id)) AS pattern_product_id,
                       (SELECT COUNT(*) FROM hollywool_kit_recipe_role ro WHERE ro.recipe_id = r.id) AS role_count
                FROM hollywool_kit_recipe r'
            . ($patternKey !== null ? ' WHERE r.pattern_key = :pk' : '')
            . ' ORDER BY r.pattern_key, r.size_key, r.recipe_key';
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->connection->fetchAllAssociative(
            $sql,
            $patternKey !== null ? ['pk' => $patternKey] : [],
        );

        $recipes = array_map(static fn (array $r): array => [
            'recipe_key' => (string) $r['recipe_key'],
            'pattern_key' => $r['pattern_key'] !== null ? (string) $r['pattern_key'] : null,
            'size_key' => (string) $r['size_key'],
            'active' => (int) $r['active'] === 1,
            'revision' => (int) $r['revision'],
            'pattern_product_id' => $r['pattern_product_id'] !== null ? (string) $r['pattern_product_id'] : null,
            'role_count' => (int) $r['role_count'],
        ], $rows);

        if ($input->getOption('json')) {
            // OUTPUT_RAW: the console formatter must not read "<...>" in values as style tags.
            $output->writeln(json_encode(
                ['pattern_key' => $patternKey, 'count' => \count($recipes), 'recipes' => $recipes],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ), OutputInterface::OUTPUT_RAW);

            return Command::SUCCESS;
        }

        (new Table($output))
            ->setHeaders(self::COLUMNS)
            ->setRows(array_map(static fn (array $r): array => [
                $r['recipe_key'],
                $r['pattern_key'] ?? '',
                $r['size_key'],
                $r['active'] ? 'yes' : 'no',
                (string) $r['revision'],
                $r['pattern_product_id'] ?? '',
                (string) $r['role_count'],
            ], $recipes))
            ->render();
        $output->writeln(\count($recipes) . ' recipe(s)');

        return Command::SUCCESS;
    }
}
