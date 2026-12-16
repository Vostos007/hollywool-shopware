<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The rollback of hollywool:kit:add-role: removes one optional add-on role (needle, marker,
 * other) and its allowed variants from a recipe, draft or published, and bumps the revision.
 * Yarn roles and required roles are never removed here: they come from the custom fields.
 */
#[AsCommand(name: 'hollywool:kit:remove-role', description: 'Remove an optional add-on role from a kit recipe')]
final class RemoveRoleCommand extends Command
{
    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('recipe', InputArgument::REQUIRED, 'Recipe key')
            ->addArgument('role', InputArgument::REQUIRED, 'Role key');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $recipeKey = (string) $input->getArgument('recipe');
        $roleKey = (string) $input->getArgument('role');
        if (!preg_match('/^[a-z][a-z0-9_]{0,63}\z/', $roleKey)) {
            $output->writeln('<error>invalid_role</error>');

            return Command::INVALID;
        }

        $result = $this->connection->transactional(static function (Connection $conn) use ($recipeKey, $roleKey): string {
            $recipe = $conn->fetchAssociative(
                'SELECT LOWER(HEX(id)) AS id FROM hollywool_kit_recipe WHERE recipe_key = :key LIMIT 1 FOR UPDATE',
                ['key' => $recipeKey],
            );
            if ($recipe === false || !\is_string($recipe['id'] ?? null)) {
                return 'recipe_not_found';
            }
            $role = $conn->fetchAssociative(
                'SELECT LOWER(HEX(id)) AS id, kind, optional FROM hollywool_kit_recipe_role
                 WHERE recipe_id = UNHEX(:recipeId) AND role_key = :role LIMIT 1',
                ['recipeId' => $recipe['id'], 'role' => $roleKey],
            );
            if ($role === false) {
                return 'role_not_found';
            }
            if (!\in_array($role['kind'] ?? null, ['needle', 'marker', 'other'], true) || (int) ($role['optional'] ?? 0) !== 1) {
                return 'role_not_removable';
            }
            // Its allowed variants go with it (ON DELETE CASCADE on the role option table).
            $conn->executeStatement('DELETE FROM hollywool_kit_recipe_role WHERE id = UNHEX(:id)', ['id' => $role['id']]);
            $conn->executeStatement(
                'UPDATE hollywool_kit_recipe SET revision = revision + 1, updated_at = UTC_TIMESTAMP(3) WHERE id = UNHEX(:recipeId)',
                ['recipeId' => $recipe['id']],
            );

            return 'ok';
        });

        if ($result !== 'ok') {
            $output->writeln('<error>' . $result . '</error>');

            return Command::FAILURE;
        }
        $output->writeln('role removed');

        return Command::SUCCESS;
    }
}
