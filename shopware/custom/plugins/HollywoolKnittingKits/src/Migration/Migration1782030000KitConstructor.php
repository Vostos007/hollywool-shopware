<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Wave 7 constructor data. A recipe is one size of one pattern; recipes of the same
 * pattern_key are the sizes of one kit page. A role names what the buyer picks
 * (yarn colour, needles, markers); role options are the exact variants allowed for
 * that role, so the page never guesses a colour or a length. Imported drafts are
 * inactive recipes with the fingerprint of the PDF they came from.
 */
final class Migration1782030000KitConstructor extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1782030000;
    }

    public function update(Connection $connection): void
    {
        $this->addKitColumn($connection, 'hollywool_kit_recipe', 'pattern_key', 'VARCHAR(64) NULL');
        $this->addKitColumn($connection, 'hollywool_kit_recipe', 'size_label', 'VARCHAR(64) NULL');
        $this->addKitColumn($connection, 'hollywool_kit_recipe', 'sort', 'SMALLINT UNSIGNED NOT NULL DEFAULT 0');
        $this->addKitColumn($connection, 'hollywool_kit_recipe', 'source_sha256', 'CHAR(64) NULL');
        $this->addKitColumn($connection, 'hollywool_kit_recipe', 'source_download_id', 'BINARY(16) NULL');

        // yarn | needle | marker | other
        $this->addKitColumn($connection, 'hollywool_kit_recipe_role', 'kind', "VARCHAR(16) NOT NULL DEFAULT 'yarn'");
        $this->addKitColumn($connection, 'hollywool_kit_recipe_role', 'optional', 'TINYINT(1) NOT NULL DEFAULT 0');
        $this->addKitColumn($connection, 'hollywool_kit_recipe_role', 'sort', 'SMALLINT UNSIGNED NOT NULL DEFAULT 0');
        // Structured needle requirement from the pattern (HW-16): diameter and, when the
        // pattern prescribes one, the exact length. NULL length means "no prescribed length".
        $this->addKitColumn($connection, 'hollywool_kit_recipe_role', 'needle_mm', 'DECIMAL(4,2) NULL');
        $this->addKitColumn($connection, 'hollywool_kit_recipe_role', 'needle_length_cm', 'SMALLINT UNSIGNED NULL');

        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `hollywool_kit_recipe_role_option` (
                `id` BINARY(16) NOT NULL,
                `role_id` BINARY(16) NOT NULL,
                `product_id` BINARY(16) NOT NULL,
                `needle_mm` DECIMAL(4,2) NULL,
                `needle_length_cm` SMALLINT UNSIGNED NULL,
                `sort` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq.hollywool_kit_role_option` (`role_id`, `product_id`),
                CONSTRAINT `fk.hollywool_kit_role_option_role`
                    FOREIGN KEY (`role_id`) REFERENCES `hollywool_kit_recipe_role` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        );

        if (!$this->indexExists($connection, 'hollywool_kit_recipe', 'idx.hollywool_kit_recipe_pattern_key')) {
            $connection->executeStatement(
                'ALTER TABLE `hollywool_kit_recipe` ADD KEY `idx.hollywool_kit_recipe_pattern_key` (`pattern_key`)',
            );
        }
        // One draft per pattern and PDF fingerprint: a repeated import changes nothing.
        if (!$this->indexExists($connection, 'hollywool_kit_recipe', 'uniq.hollywool_kit_recipe_source')) {
            $connection->executeStatement(
                'ALTER TABLE `hollywool_kit_recipe`
                 ADD UNIQUE KEY `uniq.hollywool_kit_recipe_source` (`pattern_product_id`, `source_sha256`, `size_key`)',
            );
        }
    }

    public function updateDestructive(Connection $connection): void
    {
    }

    private function addKitColumn(Connection $connection, string $table, string $column, string $definition): void
    {
        $exists = $connection->fetchOne(
            'SELECT 1 FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
            ['t' => $table, 'c' => $column],
        );
        if ($exists !== false) {
            return;
        }
        $connection->executeStatement(\sprintf('ALTER TABLE `%s` ADD COLUMN `%s` %s', $table, $column, $definition));
    }
}
