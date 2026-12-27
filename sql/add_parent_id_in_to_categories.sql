ALTER TABLE `categories`
    ADD COLUMN `parent_id`  bigint unsigned NULL     DEFAULT NULL AFTER `id`,
    ADD COLUMN `sort_order` int             NOT NULL DEFAULT 0 AFTER `meta_description`,
    ADD INDEX `idx_categories_parent_sort` (`parent_id`, `sort_order`, `name`),
    ADD CONSTRAINT `fk_categories_parent_id`
        FOREIGN KEY (`parent_id`) REFERENCES `categories` (`id`)
            ON DELETE SET NULL;
