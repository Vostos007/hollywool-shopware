<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Command;

use Doctrine\DBAL\Connection;
use Hollywool\KnittingKits\Import\PatternImportPreflight;
use Hollywool\KnittingKits\Kit\DraftRecipeKey;
use Hollywool\KnittingKits\Kit\DraftSizes;
use League\Flysystem\FilesystemOperator;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Pattern PDF to kit draft. The PDF of the chosen native download is fingerprinted by the
 * preflight (private, real PDF header, size limit, SHA-256) and an inactive recipe is created for
 * it. Nothing is read out of the PDF and nothing is guessed: roles come only from --role options
 * the staff member types, and options and publishing are separate reviewed steps
 * (hollywool:kit:add-option, hollywool:kit:publish). A draft is never shown to shoppers.
 */
#[AsCommand(name: 'hollywool:kit:import-draft', description: 'Create an inactive kit draft from a pattern PDF download')]
final class ImportDraftCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
        private readonly FilesystemOperator $privateFilesystem,
        private readonly PatternImportPreflight $preflight,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('product', InputArgument::REQUIRED, 'Parent product id (hex) of the digital pattern')
            ->addArgument('download', InputArgument::REQUIRED, 'Product download id (hex) of the PDF; no guessing by language or order')
            ->addOption('confirm-pattern', null, InputOption::VALUE_NONE, 'Staff confirmation that this digital product is a pattern')
            ->addOption('pattern-key', null, InputOption::VALUE_REQUIRED, 'Page key of the kit (a-z, 0-9, hyphen)')
            ->addOption('size', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Size as key=label, repeatable (default: draft=Draft)')
            ->addOption('role', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Role as key:kind:quantity[:optional[:needleMm[:lengthCm]]], repeatable; copied to every size');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $productId = strtolower((string) $input->getArgument('product'));
        $downloadId = strtolower((string) $input->getArgument('download'));
        if (!Uuid::isValid($productId) || !Uuid::isValid($downloadId)) {
            $output->writeln('<error>invalid_id</error>');

            return Command::INVALID;
        }
        if (!$input->getOption('confirm-pattern')) {
            // The preflight needs to know it is a pattern; only a person says so.
            $output->writeln('<error>pattern_not_confirmed</error>');

            return Command::INVALID;
        }
        $patternKey = (string) ($input->getOption('pattern-key') ?? '');
        if (!preg_match('/^[a-z0-9][a-z0-9\-]{0,63}$/', $patternKey)) {
            $output->writeln('<error>invalid_pattern_key</error>');

            return Command::INVALID;
        }

        $product = $this->connection->fetchAssociative(
            'SELECT parent_id, states FROM product WHERE id = UNHEX(:id) AND version_id = UNHEX(:v)',
            ['id' => $productId, 'v' => Defaults::LIVE_VERSION],
        );
        if ($product === false) {
            $output->writeln('<error>product_not_found</error>');

            return Command::FAILURE;
        }
        $isDownload = \is_string($product['states']) && str_contains($product['states'], 'is-download');
        $productInfo = [
            'kind' => 'pattern',
            'type' => $isDownload ? 'digital' : 'physical',
            'parent' => $product['parent_id'] === null,
        ];

        /** @var list<array{id: string, mime: ?string, private: bool, path: string}> $rows */
        $rows = array_map(static fn (array $r): array => [
            'id' => (string) $r['id'],
            'mime' => $r['mime_type'] !== null ? (string) $r['mime_type'] : null,
            'private' => (int) $r['private'] === 1,
            'path' => (string) $r['path'],
        ], $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(d.id)) AS id, m.mime_type, m.private, m.path
             FROM product_download d JOIN media m ON m.id = d.media_id
             WHERE d.product_id = UNHEX(:id) AND d.product_version_id = UNHEX(:v)',
            ['id' => $productId, 'v' => Defaults::LIVE_VERSION],
        ));
        $paths = array_column($rows, 'path', 'id');

        try {
            $result = $this->preflight->inspect(
                $productInfo,
                array_map(static fn (array $r): array => ['id' => $r['id'], 'mime' => $r['mime'], 'private' => $r['private']], $rows),
                $downloadId,
                fn (string $id) => $this->privateFilesystem->readStream($paths[$id]),
            );
        } catch (\DomainException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }
        if ($result['status'] !== 'fingerprinted') {
            $output->writeln('<error>' . $result['status'] . '</error>');

            return Command::FAILURE;
        }

        $sizes = DraftSizes::parse((array) $input->getOption('size'));
        if ($sizes === null) {
            $output->writeln('<error>invalid_size_key</error>');

            return Command::INVALID;
        }
        $roles = [];
        foreach ((array) $input->getOption('role') as $spec) {
            $parts = explode(':', (string) $spec);
            if (\count($parts) < 3 || !preg_match('/^[a-z0-9_]{1,64}$/', $parts[0]) || !\in_array($parts[1], ['yarn', 'needle', 'marker', 'other'], true) || (int) $parts[2] < 1) {
                $output->writeln('<error>invalid_role</error>');

                return Command::INVALID;
            }
            $roles[] = [
                'key' => $parts[0], 'kind' => $parts[1], 'quantity' => (int) $parts[2],
                'optional' => ($parts[3] ?? '') === 'optional',
                'mm' => isset($parts[4]) && $parts[4] !== '' ? (float) $parts[4] : null,
                'length' => isset($parts[5]) && $parts[5] !== '' ? (int) $parts[5] : null,
            ];
        }

        $sha = $result['sha256'] ?? '';
        $created = 0;
        $sort = 0;
        foreach ($sizes as ['key' => $sizeKey, 'label' => $label]) {
            $recipeKey = DraftRecipeKey::make($patternKey, $sha, $sizeKey);
            $recipeId = Uuid::randomHex();
            $inserted = $this->connection->executeStatement(
                'INSERT IGNORE INTO hollywool_kit_recipe
                   (id, recipe_key, pattern_product_id, size_key, size_label, pattern_key, sort, revision, active,
                    source_sha256, source_download_id, created_at)
                 VALUES (UNHEX(:id), :key, UNHEX(:product), :size, :label, :pattern, :sort, 1, 0,
                         :sha, UNHEX(:download), UTC_TIMESTAMP(3))',
                ['id' => $recipeId, 'key' => $recipeKey, 'product' => $productId, 'size' => $sizeKey, 'label' => $label,
                    'pattern' => $patternKey, 'sort' => $sort++, 'sha' => $sha, 'download' => $downloadId],
            );
            if ($inserted === 0) {
                continue;
            }
            ++$created;
            foreach ($roles as $i => $role) {
                $this->connection->executeStatement(
                    'INSERT INTO hollywool_kit_recipe_role
                       (id, recipe_id, role_key, quantity, kind, optional, sort, needle_mm, needle_length_cm)
                     VALUES (UNHEX(:id), UNHEX(:recipe), :role, :qty, :kind, :optional, :sort, :mm, :len)',
                    ['id' => Uuid::randomHex(), 'recipe' => $recipeId, 'role' => $role['key'], 'qty' => $role['quantity'],
                        'kind' => $role['kind'], 'optional' => $role['optional'] ? 1 : 0, 'sort' => $i,
                        'mm' => $role['mm'], 'len' => $role['length']],
                );
            }
        }

        $output->writeln(\sprintf('draft sha256=%s size=%d created=%d existing=%d (inactive; add options, then hollywool:kit:publish)', $sha, $result['size'] ?? 0, $created, \count($sizes) - $created));

        return Command::SUCCESS;
    }
}
