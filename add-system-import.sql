-- Přidá sledování importu do zakázkového systému
ALTER TABLE email_imports
    ADD COLUMN `system_order_id` INT UNSIGNED DEFAULT NULL AFTER `parsing_error`,
    ADD COLUMN `imported_to_system_at` DATETIME DEFAULT NULL AFTER `system_order_id`;
