-- =============================================================================
-- Migration: Add Payzink Payment Gateway Support
-- Date: 2026-12-20
-- Target: MySQL 5.7+ / MariaDB 10.3+
--
-- Safe to run once via phpMyAdmin or MySQL CLI:
--   mysql -u <user> -p <db_name> < backend/database/migrations/2026_12_20_add_payzink_support.sql
--
-- Note: Does NOT modify existing Stripe/PayPal records or enable live payments.
-- =============================================================================

-- 1. Extend existing payments table ENUMs to support Payzink and full lifecycle states
ALTER TABLE `payments`
  MODIFY COLUMN `payment_method` ENUM('stripe', 'paypal', 'payzink') NOT NULL,
  MODIFY COLUMN `payment_status` ENUM(
    'pending',
    'authorised',
    'completed',
    'failed',
    'cancelled',
    'partially_refunded',
    'refunded',
    'reversed'
  ) DEFAULT 'pending';

-- 2. Extend existing webhook_events table provider ENUM to include Payzink
CREATE TABLE IF NOT EXISTS `webhook_events` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `event_id` VARCHAR(255) UNIQUE NOT NULL,
  `provider` ENUM('stripe', 'paypal', 'payzink') NOT NULL,
  `event_type` VARCHAR(100) NOT NULL,
  `payload` LONGTEXT NOT NULL,
  `processed_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_event_id` (`event_id`),
  INDEX `idx_provider` (`provider`),
  INDEX `idx_event_type` (`event_type`),
  INDEX `idx_processed_at` (`processed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `webhook_events`
  MODIFY COLUMN `provider` ENUM('stripe', 'paypal', 'payzink') NOT NULL;

-- 3. Create dedicated Payzink transaction tracking table
CREATE TABLE IF NOT EXISTS `payzink_transactions` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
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
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uniq_payzink_merchant_order_ref` (`merchant_order_ref`),
  UNIQUE KEY `uniq_payzink_reference` (`payzink_reference`),
  INDEX `idx_pz_internal_order_id` (`internal_order_id`),
  INDEX `idx_pz_status` (`status`),
  INDEX `idx_pz_user_id` (`user_id`),
  INDEX `idx_pz_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Insert safe non-secret default settings (DISABLED and SANDBOX by default)
-- Uses INSERT IGNORE so existing settings are never overwritten.
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`, `setting_type`, `is_encrypted`, `description`) VALUES
  ('payzink_enabled', 'false', 'boolean', 0, 'Enable Payzink Hosted Checkout payment method'),
  ('payzink_mode', 'sandbox', 'string', 0, 'Payzink environment mode (sandbox or production)'),
  ('payzink_publishable_key', '', 'string', 0, 'Payzink publishable API key'),
  ('payzink_secret_key', '', 'string', 1, 'Payzink secret API key (encrypted)'),
  ('payzink_webhook_secret', '', 'string', 1, 'Optional Payzink webhook signing secret (encrypted)');
