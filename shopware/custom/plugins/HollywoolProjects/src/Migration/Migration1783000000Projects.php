<?php declare(strict_types=1);

namespace Hollywool\Projects\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Storefront wave 8: projects, diary, photos, materials, reactions, comments, reports.
 *
 * The draft lives in the project rows; what visitors see is only the approved copy in
 * published_revision (LOYALTY-PROJECTS-AND-COMMUNITY §3: "publish only the allowed
 * revision"). Withdrawing or hiding clears published_revision and the photo flags in
 * one statement, so nothing private or removed stays reachable.
 */
class Migration1783000000Projects extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1783000000;
    }

    public function update(Connection $connection): void
    {
        $tail = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `hollywool_project_author` (
                `customer_id` BINARY(16) NOT NULL,
                `pseudonym` VARCHAR(40) NOT NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`customer_id`)
            )' . $tail,
        );

        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `hollywool_project` (
                `id` BINARY(16) NOT NULL,
                `customer_id` BINARY(16) NOT NULL,
                `sales_channel_id` BINARY(16) NOT NULL,
                `language_id` BINARY(16) NOT NULL,
                `title` VARCHAR(160) NOT NULL,
                `pattern_product_id` BINARY(16) NULL,
                `progress_state` VARCHAR(16) NOT NULL DEFAULT \'planned\',
                `review_state` VARCHAR(16) NOT NULL DEFAULT \'none\',
                `decision_note` VARCHAR(500) NULL,
                `pending_revision` LONGTEXT NULL,
                `published_revision` LONGTEXT NULL,
                `published_state` VARCHAR(16) NULL,
                `published_pattern_id` BINARY(16) NULL,
                `published_score` INT UNSIGNED NOT NULL DEFAULT 0,
                `published_at` DATETIME(3) NULL,
                `public_slug` VARCHAR(190) NULL,
                `indexable` TINYINT(1) NOT NULL DEFAULT 0,
                `hidden_at` DATETIME(3) NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq.hollywool_project_slug` (`public_slug`),
                KEY `idx.hollywool_project_customer` (`customer_id`, `sales_channel_id`),
                KEY `idx.hollywool_project_gallery` (`sales_channel_id`, `published_state`, `published_score`),
                KEY `idx.hollywool_project_pattern` (`published_pattern_id`),
                KEY `idx.hollywool_project_review` (`review_state`)
            )' . $tail,
        );

        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `hollywool_project_update` (
                `id` BINARY(16) NOT NULL,
                `project_id` BINARY(16) NOT NULL,
                `stage` VARCHAR(16) NULL,
                `body` TEXT NOT NULL,
                `is_public` TINYINT(1) NOT NULL DEFAULT 0,
                `created_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx.hollywool_project_update_project` (`project_id`, `created_at`),
                CONSTRAINT `fk.hollywool_project_update_project`
                    FOREIGN KEY (`project_id`) REFERENCES `hollywool_project` (`id`) ON DELETE CASCADE
            )' . $tail,
        );

        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `hollywool_project_photo` (
                `id` BINARY(16) NOT NULL,
                `project_id` BINARY(16) NOT NULL,
                `update_id` BINARY(16) NULL,
                `file_name` VARCHAR(80) NOT NULL,
                `width` INT UNSIGNED NOT NULL,
                `height` INT UNSIGNED NOT NULL,
                `alt` VARCHAR(160) NULL,
                `is_public` TINYINT(1) NOT NULL DEFAULT 0,
                `is_published` TINYINT(1) NOT NULL DEFAULT 0,
                `created_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx.hollywool_project_photo_project` (`project_id`),
                CONSTRAINT `fk.hollywool_project_photo_project`
                    FOREIGN KEY (`project_id`) REFERENCES `hollywool_project` (`id`) ON DELETE CASCADE
            )' . $tail,
        );

        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `hollywool_project_material` (
                `id` BINARY(16) NOT NULL,
                `project_id` BINARY(16) NOT NULL,
                `product_id` BINARY(16) NULL,
                `custom_label` VARCHAR(160) NULL,
                `quantity` INT UNSIGNED NULL,
                `unit` VARCHAR(16) NULL,
                `created_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx.hollywool_project_material_project` (`project_id`),
                KEY `idx.hollywool_project_material_product` (`product_id`),
                CONSTRAINT `fk.hollywool_project_material_project`
                    FOREIGN KEY (`project_id`) REFERENCES `hollywool_project` (`id`) ON DELETE CASCADE
            )' . $tail,
        );

        // One support reaction per member and project: the pair is the key.
        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `hollywool_project_reaction` (
                `project_id` BINARY(16) NOT NULL,
                `customer_id` BINARY(16) NOT NULL,
                `created_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`project_id`, `customer_id`),
                CONSTRAINT `fk.hollywool_project_reaction_project`
                    FOREIGN KEY (`project_id`) REFERENCES `hollywool_project` (`id`) ON DELETE CASCADE
            )' . $tail,
        );

        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `hollywool_project_comment` (
                `id` BINARY(16) NOT NULL,
                `project_id` BINARY(16) NOT NULL,
                `parent_id` BINARY(16) NULL,
                `customer_id` BINARY(16) NOT NULL,
                `pseudonym` VARCHAR(40) NOT NULL,
                `body` TEXT NOT NULL,
                `state` VARCHAR(16) NOT NULL DEFAULT \'visible\',
                `created_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx.hollywool_project_comment_project` (`project_id`, `state`, `created_at`),
                KEY `idx.hollywool_project_comment_rate` (`customer_id`, `created_at`),
                CONSTRAINT `fk.hollywool_project_comment_project`
                    FOREIGN KEY (`project_id`) REFERENCES `hollywool_project` (`id`) ON DELETE CASCADE
            )' . $tail,
        );

        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `hollywool_project_report` (
                `id` BINARY(16) NOT NULL,
                `project_id` BINARY(16) NOT NULL,
                `comment_id` BINARY(16) NULL,
                `customer_id` BINARY(16) NOT NULL,
                `reason` VARCHAR(300) NOT NULL,
                `resolved_at` DATETIME(3) NULL,
                `created_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx.hollywool_project_report_open` (`resolved_at`, `created_at`),
                CONSTRAINT `fk.hollywool_project_report_project`
                    FOREIGN KEY (`project_id`) REFERENCES `hollywool_project` (`id`) ON DELETE CASCADE
            )' . $tail,
        );
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
