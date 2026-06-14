-- Testovací tabulka pro import emailů ze Shopify/Etsy
-- Spustit samostatně ve stejné DB jako zakazky-admin

CREATE TABLE IF NOT EXISTS `email_imports` (
  `id`               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `gmail_message_id` VARCHAR(255) NOT NULL,
  `gmail_thread_id`  VARCHAR(255) NOT NULL DEFAULT '',
  `source_platform`  ENUM('shopify','etsy','unknown') NOT NULL DEFAULT 'unknown',
  `order_number`     VARCHAR(50)   DEFAULT NULL,
  `customer_name`    VARCHAR(255)  DEFAULT NULL,
  `customer_email`   VARCHAR(255)  DEFAULT NULL,
  `email_subject`    VARCHAR(1000) DEFAULT NULL,
  `email_from`       VARCHAR(500)  DEFAULT NULL,
  `email_to`         VARCHAR(500)  DEFAULT NULL,
  `email_received_at` DATETIME     DEFAULT NULL,
  `raw_email_html`   LONGTEXT      DEFAULT NULL,
  `raw_email_text`   LONGTEXT      DEFAULT NULL,
  `parsed_data_json` JSON          DEFAULT NULL,
  `parsing_status`   ENUM('imported','parsed','parse_error','duplicate','ignored') NOT NULL DEFAULT 'imported',
  `parsing_error`    TEXT          DEFAULT NULL,
  `created_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gmail_message_id` (`gmail_message_id`),
  KEY `idx_source_platform`  (`source_platform`),
  KEY `idx_parsing_status`   (`parsing_status`),
  KEY `idx_email_received_at` (`email_received_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
