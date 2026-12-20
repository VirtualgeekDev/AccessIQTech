-- =============================================================================
-- AccessIQ Tech - Complete MySQL Database Schema (From Scratch)
-- Compatible with: MySQL 5.7+ / MySQL 8.0+ / MariaDB 10.3+
-- Generated: 2026-12-20
--
-- Usage (phpMyAdmin):
--   1. Create or select your database in phpMyAdmin.
--   2. Open the "Import" tab and upload this file, then click "Go".
--      (If your hosting account already created the DB, remove/ignore the
--       CREATE DATABASE / USE lines if your user lacks CREATE privileges.)
--
-- Usage (MySQL CLI):
--   mysql -u <db_user> -p < backend/database/schema.sql
--
-- Tables included (17 total):
--   1.  users
--   2.  plans
--   3.  subscriptions
--   4.  scans
--   5.  ai_fixes
--   6.  monitoring_configs
--   7.  user_integrations
--   8.  blog_posts
--   9.  payments
--   10. payzink_transactions
--   11. webhook_events
--   12. settings
--   13. email_logs
--   14. analytics
--   15. contact_submissions
--   16. rate_limits
--   17. security_logs
-- =============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';
SET FOREIGN_KEY_CHECKS = 0;

-- Uncomment if running with a privileged MySQL user on a brand-new server:
-- CREATE DATABASE IF NOT EXISTS `accessiq_tech`
--   CHARACTER SET utf8mb4
--   COLLATE utf8mb4_unicode_ci;
-- USE `accessiq_tech`;

-- -----------------------------------------------------------------------------
-- 1. users (includes profile & email preference columns used by profile.php)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `users` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(255) NOT NULL,
  `email` VARCHAR(255) NOT NULL,
  `company` VARCHAR(255) NULL,
  `job_title` VARCHAR(255) NULL,
  `phone` VARCHAR(50) NULL,
  `timezone` VARCHAR(100) NULL,
  `email_reports` BOOLEAN NOT NULL DEFAULT TRUE,
  `trial_reminders` BOOLEAN NOT NULL DEFAULT TRUE,
  `security_alerts` BOOLEAN NOT NULL DEFAULT TRUE,
  `product_updates` BOOLEAN NOT NULL DEFAULT FALSE,
  `marketing_emails` BOOLEAN NOT NULL DEFAULT FALSE,
  `password_hash` VARCHAR(255) NOT NULL,
  `role` ENUM('user', 'admin') NOT NULL DEFAULT 'user',
  `email_verified` BOOLEAN NOT NULL DEFAULT FALSE,
  `verification_token` VARCHAR(255) NULL,
  `reset_token` VARCHAR(255) NULL,
  `reset_token_expires` DATETIME NULL,
  `trial_expires_at` DATETIME NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_users_email` (`email`),
  INDEX `idx_users_verification_token` (`verification_token`),
  INDEX `idx_users_reset_token` (`reset_token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 2. plans
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `plans` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(100) NOT NULL,
  `slug` VARCHAR(50) NOT NULL,
  `price_monthly` DECIMAL(10,2) NOT NULL,
  `price_annual` DECIMAL(10,2) NOT NULL,
  `features` JSON NOT NULL,
  `is_popular` BOOLEAN NOT NULL DEFAULT FALSE,
  `is_active` BOOLEAN NOT NULL DEFAULT TRUE,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_plans_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 3. subscriptions
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `subscriptions` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `user_id` INT NOT NULL,
  `plan_id` INT NOT NULL,
  `status` ENUM('trialing', 'active', 'canceled', 'expired', 'past_due') NOT NULL DEFAULT 'trialing',
  `billing_cycle` ENUM('monthly', 'annual') NOT NULL DEFAULT 'monthly',
  `stripe_subscription_id` VARCHAR(255) NULL,
  `stripe_customer_id` VARCHAR(255) NULL,
  `paypal_subscription_id` VARCHAR(255) NULL,
  `paypal_customer_id` VARCHAR(255) NULL,
  `current_period_start` DATETIME NULL,
  `current_period_end` DATETIME NULL,
  `trial_start` DATETIME NULL,
  `trial_end` DATETIME NULL,
  `canceled_at` DATETIME NULL,
  `started_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_subscriptions_user_id` (`user_id`),
  INDEX `idx_subscriptions_status` (`status`),
  INDEX `idx_subscriptions_stripe_sub` (`stripe_subscription_id`),
  INDEX `idx_subscriptions_paypal_sub` (`paypal_subscription_id`),
  CONSTRAINT `fk_subscriptions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_subscriptions_plan` FOREIGN KEY (`plan_id`) REFERENCES `plans` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 4. scans
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `scans` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `user_id` INT NOT NULL,
  `url` VARCHAR(2048) NOT NULL,
  `status` ENUM('pending', 'scanning', 'completed', 'failed') NOT NULL DEFAULT 'pending',
  `report_json` JSON NULL,
  `score` INT NULL,
  `issues_found` INT NOT NULL DEFAULT 0,
  `scan_duration` INT NULL COMMENT 'Duration in seconds',
  `error_message` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `completed_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  INDEX `idx_scans_user_id` (`user_id`),
  INDEX `idx_scans_status` (`status`),
  INDEX `idx_scans_created_at` (`created_at`),
  INDEX `idx_scans_score` (`score`),
  CONSTRAINT `fk_scans_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 5. ai_fixes
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ai_fixes` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `user_id` INT NOT NULL,
  `scan_id` INT NOT NULL,
  `issue_type` VARCHAR(100) NOT NULL,
  `issue_index` INT NOT NULL,
  `fix_description` TEXT NOT NULL,
  `status` ENUM('applied', 'failed', 'reverted') NOT NULL DEFAULT 'applied',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_ai_fixes_user_scan` (`user_id`, `scan_id`),
  INDEX `idx_ai_fixes_issue_type` (`issue_type`),
  CONSTRAINT `fk_ai_fixes_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ai_fixes_scan` FOREIGN KEY (`scan_id`) REFERENCES `scans` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 6. monitoring_configs
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `monitoring_configs` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `user_id` INT NOT NULL,
  `url` VARCHAR(2048) NOT NULL,
  `frequency` ENUM('daily', 'weekly', 'monthly') NOT NULL DEFAULT 'weekly',
  `alert_threshold` ENUM('any', 'critical', 'score_drop') NOT NULL DEFAULT 'any',
  `notification_email` BOOLEAN NOT NULL DEFAULT TRUE,
  `notification_slack` BOOLEAN NOT NULL DEFAULT FALSE,
  `notification_webhook` BOOLEAN NOT NULL DEFAULT FALSE,
  `webhook_url` VARCHAR(2048) NULL,
  `slack_channel` VARCHAR(255) NULL,
  `is_active` BOOLEAN NOT NULL DEFAULT TRUE,
  `last_scan_at` TIMESTAMP NULL,
  `next_scan_at` TIMESTAMP NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_monitoring_user_id` (`user_id`),
  INDEX `idx_monitoring_next_scan` (`next_scan_at`),
  INDEX `idx_monitoring_active` (`is_active`),
  CONSTRAINT `fk_monitoring_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 7. user_integrations
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_integrations` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `user_id` INT NOT NULL,
  `integration_type` ENUM('wordpress', 'github', 'slack', 'shopify', 'figma', 'zapier') NOT NULL,
  `integration_name` VARCHAR(255) NOT NULL,
  `config_data` JSON NOT NULL,
  `is_active` BOOLEAN NOT NULL DEFAULT TRUE,
  `last_sync_at` TIMESTAMP NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_user_integration` (`user_id`, `integration_type`, `integration_name`),
  INDEX `idx_user_integrations_user_id` (`user_id`),
  INDEX `idx_user_integrations_type` (`integration_type`),
  INDEX `idx_user_integrations_active` (`is_active`),
  CONSTRAINT `fk_user_integrations_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 8. blog_posts
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `blog_posts` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `title` VARCHAR(255) NOT NULL,
  `slug` VARCHAR(255) NOT NULL,
  `excerpt` TEXT NOT NULL,
  `content` LONGTEXT NOT NULL,
  `author_id` INT NOT NULL,
  `author_name` VARCHAR(255) NOT NULL,
  `category` VARCHAR(100) NOT NULL,
  `tags` JSON NOT NULL,
  `image` VARCHAR(500) NOT NULL,
  `published` BOOLEAN NOT NULL DEFAULT FALSE,
  `seo_title` VARCHAR(255) NULL,
  `seo_description` TEXT NULL,
  `seo_keywords` JSON NULL,
  `read_time` VARCHAR(20) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_blog_posts_slug` (`slug`),
  INDEX `idx_blog_posts_category` (`category`),
  INDEX `idx_blog_posts_published` (`published`),
  INDEX `idx_blog_posts_created_at` (`created_at`),
  CONSTRAINT `fk_blog_posts_author` FOREIGN KEY (`author_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 9. payments (Stripe, PayPal, Payzink)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `payments` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `order_id` VARCHAR(50) NOT NULL,
  `email` VARCHAR(255) NOT NULL,
  `full_name` VARCHAR(255) NOT NULL,
  `phone` VARCHAR(50) NULL,
  `product` VARCHAR(255) NOT NULL,
  `price` DECIMAL(10,2) NOT NULL,
  `currency` CHAR(3) NOT NULL,
  `payment_method` ENUM('stripe', 'paypal', 'payzink') NOT NULL,
  `payment_status` ENUM(
    'pending',
    'authorised',
    'completed',
    'failed',
    'cancelled',
    'partially_refunded',
    'refunded',
    'reversed'
  ) NOT NULL DEFAULT 'pending',
  `transaction_id` VARCHAR(255) NULL,
  `gateway_response` JSON NULL,
  `ip_address` VARCHAR(45) NULL,
  `user_agent` TEXT NULL,
  `adult_pack` BOOLEAN NOT NULL DEFAULT FALSE,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_payments_order_id` (`order_id`),
  INDEX `idx_payments_email` (`email`),
  INDEX `idx_payments_status` (`payment_status`),
  INDEX `idx_payments_transaction_id` (`transaction_id`),
  INDEX `idx_payments_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 10. payzink_transactions (Hosted Checkout & webhook state tracking)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `payzink_transactions` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `internal_order_id` VARCHAR(64) NOT NULL,
  `merchant_order_ref` VARCHAR(80) NOT NULL,
  `payzink_reference` VARCHAR(100) NULL,
  `source_flow` VARCHAR(32) NOT NULL DEFAULT 'private_checkout',
  `user_id` INT NULL,
  `plan_id` INT NULL,
  `billing_cycle` VARCHAR(20) NULL,
  `subscription_id` INT NULL,
  `action_type` VARCHAR(20) NOT NULL DEFAULT 'PURCHASE',
  `amount_major` DECIMAL(10,2) NOT NULL,
  `amount_minor` BIGINT UNSIGNED NOT NULL,
  `currency` CHAR(3) NOT NULL,
  `status` ENUM(
    'pending',
    'authorised',
    'completed',
    'failed',
    'cancelled',
    'partially_refunded',
    'refunded',
    'reversed'
  ) NOT NULL DEFAULT 'pending',
  `payzink_state` VARCHAR(40) NOT NULL DEFAULT 'STARTED',
  `last_event_id` VARCHAR(255) NULL,
  `last_event_type` VARCHAR(100) NULL,
  `last_event_at` DATETIME NULL,
  `checkout_url` TEXT NULL,
  `checkout_expires_at` DATETIME NULL,
  `status_code` VARCHAR(32) NULL,
  `status_message` VARCHAR(255) NULL,
  `customer_email` VARCHAR(255) NULL,
  `metadata` LONGTEXT NULL,
  `fulfilled_at` DATETIME NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_payzink_merchant_order_ref` (`merchant_order_ref`),
  UNIQUE KEY `uniq_payzink_reference` (`payzink_reference`),
  INDEX `idx_pz_internal_order_id` (`internal_order_id`),
  INDEX `idx_pz_status` (`status`),
  INDEX `idx_pz_user_id` (`user_id`),
  INDEX `idx_pz_created_at` (`created_at`),
  CONSTRAINT `fk_pz_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pz_plan` FOREIGN KEY (`plan_id`) REFERENCES `plans` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pz_subscription` FOREIGN KEY (`subscription_id`) REFERENCES `subscriptions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 11. webhook_events (idempotent webhook log for Stripe, PayPal, Payzink)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `webhook_events` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `event_id` VARCHAR(255) NOT NULL,
  `provider` ENUM('stripe', 'paypal', 'payzink') NOT NULL,
  `event_type` VARCHAR(100) NOT NULL,
  `payload` LONGTEXT NOT NULL,
  `processed_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_webhook_event_id` (`event_id`),
  INDEX `idx_webhook_provider` (`provider`),
  INDEX `idx_webhook_event_type` (`event_type`),
  INDEX `idx_webhook_processed_at` (`processed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 12. settings
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `settings` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `setting_key` VARCHAR(100) NOT NULL,
  `setting_value` TEXT NULL,
  `setting_type` ENUM('string', 'boolean', 'integer', 'json') NOT NULL DEFAULT 'string',
  `is_encrypted` BOOLEAN NOT NULL DEFAULT FALSE,
  `description` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_settings_key` (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 13. email_logs
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `email_logs` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `user_id` INT NULL,
  `email_to` VARCHAR(255) NOT NULL,
  `email_type` ENUM(
    'verification',
    'password_reset',
    'trial_reminder',
    'subscription_update',
    'contact_form',
    'contact_confirmation',
    'test'
  ) NOT NULL,
  `subject` VARCHAR(255) NOT NULL,
  `status` ENUM('sent', 'failed', 'bounced') NOT NULL DEFAULT 'sent',
  `sent_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_email_logs_user_id` (`user_id`),
  INDEX `idx_email_logs_type` (`email_type`),
  INDEX `idx_email_logs_sent_at` (`sent_at`),
  CONSTRAINT `fk_email_logs_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 14. analytics
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `analytics` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `metric_name` VARCHAR(100) NOT NULL,
  `metric_value` DECIMAL(15,2) NOT NULL,
  `metric_date` DATE NOT NULL,
  `additional_data` JSON NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_analytics_metric_date` (`metric_name`, `metric_date`),
  INDEX `idx_analytics_metric_name` (`metric_name`),
  INDEX `idx_analytics_metric_date` (`metric_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 15. contact_submissions
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `contact_submissions` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(255) NOT NULL,
  `email` VARCHAR(255) NOT NULL,
  `company` VARCHAR(255) NULL,
  `subject` VARCHAR(255) NOT NULL,
  `message` TEXT NOT NULL,
  `ip_address` VARCHAR(45) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_contact_email` (`email`),
  INDEX `idx_contact_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 16. rate_limits
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `rate_limits` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `identifier` VARCHAR(255) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_rate_limits_identifier_time` (`identifier`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 17. security_logs
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `security_logs` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `event` VARCHAR(100) NOT NULL,
  `details` JSON NULL,
  `severity` ENUM('info', 'warning', 'error', 'critical') NOT NULL DEFAULT 'info',
  `ip_address` VARCHAR(45) NULL,
  `user_agent` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_security_logs_event` (`event`),
  INDEX `idx_security_logs_severity` (`severity`),
  INDEX `idx_security_logs_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- =============================================================================
-- Default Seed Data (Safe & Idempotent - No Hardcoded Secrets)
-- =============================================================================

-- Default subscription plans
INSERT IGNORE INTO `plans` (`name`, `slug`, `price_monthly`, `price_annual`, `features`, `is_popular`, `is_active`) VALUES
  ('Starter', 'starter', 29.00, 290.00,
   '["Up to 5 website scans per month","Basic accessibility reports","Email support","WCAG 2.1 AA compliance checks"]',
   FALSE, TRUE),
  ('Professional', 'pro', 79.00, 790.00,
   '["Up to 25 website scans per month","Advanced AI-powered reports","One-click fix suggestions","Priority email support","API access","Custom branding"]',
   TRUE, TRUE),
  ('Enterprise', 'enterprise', 199.00, 1990.00,
   '["Unlimited website scans","White-label solutions","Dedicated account manager","Phone support","Advanced integrations","Custom reporting"]',
   FALSE, TRUE);

-- Default application settings (all payment gateways disabled & secrets empty)
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`, `setting_type`, `is_encrypted`, `description`) VALUES
  ('payment_required', 'true', 'boolean', FALSE, 'Require payment during SaaS checkout'),
  ('stripe_enabled', 'false', 'boolean', FALSE, 'Enable Stripe payment processing'),
  ('stripe_publishable_key', '', 'string', FALSE, 'Stripe publishable key'),
  ('stripe_secret_key', '', 'string', TRUE, 'Stripe secret key (encrypted)'),
  ('stripe_webhook_secret', '', 'string', TRUE, 'Stripe webhook signing secret (encrypted)'),
  ('paypal_enabled', 'false', 'boolean', FALSE, 'Enable PayPal payment processing'),
  ('paypal_client_id', '', 'string', FALSE, 'PayPal client ID'),
  ('paypal_secret', '', 'string', TRUE, 'PayPal client secret (encrypted)'),
  ('paypal_webhook_id', '', 'string', TRUE, 'PayPal webhook ID (encrypted)'),
  ('payzink_enabled', 'false', 'boolean', FALSE, 'Enable Payzink Hosted Checkout payment method'),
  ('payzink_mode', 'sandbox', 'string', FALSE, 'Payzink environment mode (sandbox or production)'),
  ('payzink_publishable_key', '', 'string', FALSE, 'Payzink publishable API key'),
  ('payzink_secret_key', '', 'string', TRUE, 'Payzink secret API key (encrypted)'),
  ('payzink_webhook_secret', '', 'string', TRUE, 'Optional Payzink webhook signing secret (encrypted)'),
  ('trial_length_days', '14', 'integer', FALSE, 'Free trial length in days'),
  ('site_name', 'AccessIQ Tech', 'string', FALSE, 'Site name'),
  ('support_email', 'support@accessiqtech.net', 'string', FALSE, 'Support email address'),
  ('smtp_host', 'smtp.hostinger.com', 'string', FALSE, 'SMTP server host'),
  ('smtp_port', '587', 'integer', FALSE, 'SMTP server port'),
  ('smtp_username', 'contact@accessiqtech.net', 'string', FALSE, 'SMTP username'),
  ('smtp_password', '', 'string', TRUE, 'SMTP password (set via Admin Panel or .env)'),
  ('smtp_encryption', 'tls', 'string', FALSE, 'SMTP encryption type (tls or ssl)'),
  ('google_analytics_id', '', 'string', FALSE, 'Google Analytics tracking ID'),
  ('sentry_dsn', '', 'string', TRUE, 'Sentry DSN for error tracking');

-- Optional: Create your first admin user after generating a bcrypt hash via PHP:
--   php -r "echo password_hash('YOUR_STRONG_PASSWORD', PASSWORD_BCRYPT) . PHP_EOL;"
-- Then uncomment and run:
-- INSERT IGNORE INTO `users` (`name`, `email`, `password_hash`, `role`, `email_verified`, `trial_expires_at`)
-- VALUES ('Admin User', 'admin@accessiqtech.net', '$2y$10$REPLACE_WITH_YOUR_BCRYPT_HASH', 'admin', TRUE, DATE_ADD(NOW(), INTERVAL 30 DAY));

SELECT 'AccessIQ Tech schema (17 tables) created successfully!' AS message;
