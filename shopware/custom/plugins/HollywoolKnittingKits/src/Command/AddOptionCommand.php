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

/** Allows one exact variant in a role of a recipe (draft or published). Bumps the revision. */
#[AsCommand(name: 'hollywool:kit:add-option', description: 'Allow an exact variant in a kit role')]
final class AddOptionCommand extends Command
{
    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('recipe', InputArgument::REQUIRED, 'Recipe key')
            ->addArgument('role', InputArgument::REQUIRED, 'Role key')
            ->addArgument('variant', InputArgument::REQUIRED, 'Variant or simple product id (hex), never a parent with variants')
            ->addOption('needle-mm', null, InputOption::VALUE_REQUIRED, 'Diameter of this needle variant, mm')
            ->addOption('needle-length', null, InputOption::VALUE_REQUIRED, 'Length of this needle variant, cm');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $variant = strtolower((string) $input->getArgument('variant'));
        if (!Uuid::isValid($variant)) {
            $output->writeln('<error>invalid_id</error>');

            return Command::INVALID;
        }
        $isVariant = $this->connection->fetchOne(
            'SELECT 1 FROM product WHERE id = UNHEX(:id) AND (child_count IS NULL OR child_count = 0) LIMIT 1',
            ['id' => $variant],
        );
        if ($isVariant === false) {
            $output->writeln('<error>not_a_variant</error>');

            return Command::FAILURE;
        }
        $recipeKey = (string) $input->getArgument('recipe');
        $roleKey = (string) $input->getArgument('role');
        $mm = $input->getOption('needle-mm');
        $len = $input->getOption('needle-length');

        $added = $this->connection->transactional(static function (Connection $conn) use ($recipeKey, $roleKey, $variant, $mm, $len): bool {
            $recipeRow = $conn->fetchAssociative(
                'SELECT LOWER(HEX(id)) AS id FROM hollywool_kit_recipe WHERE recipe_key = :key LIMIT 1 FOR UPDATE',
                ['key' => $recipeKey],
            );
            if ($recipeRow === false || !\is_string($recipeRow['id'] ?? null)) {
                return false;
            }
            $recipeId = (string) $recipeRow['id'];

            $roleId = $conn->fetchOne(
                'SELECT LOWER(HEX(id)) FROM hollywool_kit_recipe_role
                 WHERE recipe_id = UNHEX(:recipeId) AND role_key = :role
                 LIMIT 1',
                ['recipeId' => $recipeId, 'role' => $roleKey],
            );
            if (!\is_string($roleId)) {
                return false;
            }

            $conn->executeStatement(
                'INSERT INTO hollywool_kit_recipe_role_option (id, role_id, product_id, needle_mm, needle_length_cm, sort)
                 VALUES (UNHEX(:id), UNHEX(:role), UNHEX(:product), :mm, :len, 0)
                 ON DUPLICATE KEY UPDATE needle_mm = VALUES(needle_mm), needle_length_cm = VALUES(needle_length_cm)',
                ['id' => Uuid::randomHex(), 'role' => $roleId, 'product' => $variant,
                    'mm' => $mm !== null ? (float) $mm : null, 'len' => $len !== null ? (int) $len : null],
            );
            // Options decide what the buyer can pick: a page open before the change must not add against the old list.
            $conn->executeStatement(
                'UPDATE hollywool_kit_recipe SET revision = revision + 1, updated_at = UTC_TIMESTAMP(3) WHERE id = UNHEX(:recipeId)',
                ['recipeId' => $recipeId],
            );

            return true;
        });

        if (!$added) {
            $output->writeln('<error>role_not_found</error>');

            return Command::FAILURE;
        }
        $output->writeln('option added');

        return Command::SUCCESS;
    }
}
