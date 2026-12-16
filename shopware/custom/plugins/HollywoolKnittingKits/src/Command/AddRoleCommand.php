<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Command;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Adds one optional role (needles, markers, other) to a recipe, draft or published.
 * Yarn is not allowed here: yarn roles come from custom fields via sync. The role starts
 * with no options (hollywool:kit:add-option fills them) and never changes the base kit
 * price, because optional = 1. Bumps the revision.
 */
#[AsCommand(name: 'hollywool:kit:add-role', description: 'Add an optional role (needles, markers) to a kit recipe')]
final class AddRoleCommand extends Command
{
    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('recipe', InputArgument::REQUIRED, 'Recipe key')
            ->addArgument('role', InputArgument::REQUIRED, 'Role key (a-z, 0-9, underscore)')
            ->addArgument('kind', InputArgument::REQUIRED, 'needle | marker | other; yarn goes through custom fields + sync')
            ->addOption('quantity', null, InputOption::VALUE_REQUIRED, 'Units of this role per kit (default 1)')
            ->addOption('needle-mm', null, InputOption::VALUE_REQUIRED, 'Diameter the pattern prescribes, mm (required for needle)')
            ->addOption('needle-length', null, InputOption::VALUE_REQUIRED, 'Prescribed needle length, cm (needle only)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $recipeKey = (string) $input->getArgument('recipe');
        $roleKey = (string) $input->getArgument('role');
        $kind = (string) $input->getArgument('kind');
        $quantity = $input->getOption('quantity') ?? 1;
        $mm = $input->getOption('needle-mm');
        $len = $input->getOption('needle-length');

        if (!\in_array($kind, ['needle', 'marker', 'other'], true)) {
            $output->writeln('<error>invalid_kind</error>');

            return Command::INVALID;
        }
        // A letter first: a numeric key would become an integer form key and the page would drop it.
        if (!preg_match('/^[a-z][a-z0-9_]{0,63}\z/', $roleKey)) {
            $output->writeln('<error>invalid_role</error>');

            return Command::INVALID;
        }
        if (!\is_int($quantity) && !ctype_digit((string) $quantity)) {
            $output->writeln('<error>invalid_quantity</error>');

            return Command::INVALID;
        }
        $quantity = (int) $quantity;
        if ($quantity < 1 || $quantity > 99) {
            $output->writeln('<error>invalid_quantity</error>');

            return Command::INVALID;
        }
        if ($kind === 'needle') {
            // Knitting needles: 1.0-25.0 mm in steps of 0.05 (the column keeps two decimals).
            $mmValue = \is_numeric($mm) ? (float) $mm : null;
            if ($mmValue === null || !is_finite($mmValue) || $mmValue < 1.0 || $mmValue > 25.0
                || abs(round($mmValue * 20) - $mmValue * 20) > 1e-6) {
                $output->writeln('<error>invalid_needle_mm</error>');

                return Command::INVALID;
            }
            if ($len !== null && (!preg_match('/^[0-9]{1,3}\z/', (string) $len) || (int) $len < 10 || (int) $len > 300)) {
                $output->writeln('<error>invalid_needle_length</error>');

                return Command::INVALID;
            }
        } elseif ($mm !== null || $len !== null) {
            $output->writeln('<error>invalid_needle_option</error>');

            return Command::INVALID;
        }

        $result = $this->connection->transactional(static function (Connection $conn) use ($recipeKey, $roleKey, $kind, $quantity, $mm, $len): string {
            $recipeRow = $conn->fetchAssociative(
                'SELECT LOWER(HEX(id)) AS id FROM hollywool_kit_recipe WHERE recipe_key = :key LIMIT 1 FOR UPDATE',
                ['key' => $recipeKey],
            );
            if ($recipeRow === false || !\is_string($recipeRow['id'] ?? null)) {
                return 'recipe_not_found';
            }
            $recipeId = (string) $recipeRow['id'];

            $exists = $conn->fetchOne(
                'SELECT 1 FROM hollywool_kit_recipe_role
                 WHERE recipe_id = UNHEX(:recipeId) AND role_key = :role
                 LIMIT 1',
                ['recipeId' => $recipeId, 'role' => $roleKey],
            );
            if ($exists !== false) {
                return 'role_exists';
            }

            $sort = (int) $conn->fetchOne(
                'SELECT COALESCE(MAX(sort) + 1, 0) FROM hollywool_kit_recipe_role WHERE recipe_id = UNHEX(:recipeId)',
                ['recipeId' => $recipeId],
            );

            $conn->executeStatement(
                'INSERT INTO hollywool_kit_recipe_role
                   (id, recipe_id, role_key, quantity, kind, optional, sort, needle_mm, needle_length_cm)
                 VALUES (UNHEX(:id), UNHEX(:recipe), :role, :qty, :kind, 1, :sort, :mm, :len)',
                ['id' => Uuid::randomHex(), 'recipe' => $recipeId, 'role' => $roleKey, 'qty' => $quantity,
                    'kind' => $kind, 'sort' => $sort,
                    'mm' => $mm !== null ? (float) $mm : null, 'len' => $len !== null ? (int) $len : null],
            );
            // Same as add-option: a page open before the change must not add against the old role set.
            $conn->executeStatement(
                'UPDATE hollywool_kit_recipe SET revision = revision + 1, updated_at = UTC_TIMESTAMP(3) WHERE id = UNHEX(:recipeId)',
                ['recipeId' => $recipeId],
            );

            return 'ok';
        });

        if ($result !== 'ok') {
            $output->writeln('<error>' . $result . '</error>');

            return Command::FAILURE;
        }
        $output->writeln('role added');

        return Command::SUCCESS;
    }
}
