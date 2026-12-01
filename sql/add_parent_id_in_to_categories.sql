ALTER TABLE `categories`
    ADD COLUMN `parent_id` bigint unsigned NULL DEFAULT NULL AFTER `id`,
    ADD INDEX `idx_categories_parent_id` (`parent_id`),
    ADD CONSTRAINT `fk_categories_parent_id`
        FOREIGN KEY (`parent_id`) REFERENCES `categories` (`id`)
            ON DELETE SET NULL;
