-- ============================================================================
-- MedEx Olongapo — tables used by the PHP backend
-- Run AFTER medex_mysql_schema.sql (the PHP API also creates these automatically
-- on first start, so running this file by hand is optional).
--
-- The old Node server kept these things in memory (lost on restart). PHP starts a
-- fresh process for every request, so they are stored in MySQL instead.
-- ============================================================================

SET NAMES utf8mb4;

-- Sign-in sessions: one row per issued token, so logout and suspensions can revoke it.
CREATE TABLE IF NOT EXISTS `user_sessions` (
  `jti` CHAR(32) NOT NULL,
  `user_id` INT NOT NULL,
  `issued_at` DATETIME NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `revoked_at` DATETIME NULL,
  PRIMARY KEY (`jti`),
  KEY `idx_user_sessions_user` (`user_id`, `revoked_at`),
  KEY `idx_user_sessions_expires` (`expires_at`),
  CONSTRAINT `fk_user_sessions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Login / admin-setup attempts for rate limiting (sliding window).
CREATE TABLE IF NOT EXISTS `auth_rate_limits` (
  `attempt_id` BIGINT NOT NULL AUTO_INCREMENT,
  `bucket_key` VARCHAR(320) NOT NULL,
  `attempted_at` DATETIME NOT NULL,
  PRIMARY KEY (`attempt_id`),
  KEY `idx_rate_bucket_time` (`bucket_key`(191), `attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Live-update events read by GET /api/realtime/poll (kept ~10 minutes).
CREATE TABLE IF NOT EXISTS `realtime_events` (
  `event_id` BIGINT NOT NULL AUTO_INCREMENT,
  `frame` MEDIUMTEXT NOT NULL, -- product rows can carry long image paths
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`event_id`),
  KEY `idx_realtime_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GCash checkout sessions (PayMongo or sandbox). idempotency_key makes retries reuse a session.
CREATE TABLE IF NOT EXISTS `payment_sessions` (
  `session_id` VARCHAR(120) NOT NULL,
  `order_id` INT NOT NULL,
  `order_code` VARCHAR(64) NOT NULL,
  `idempotency_key` VARCHAR(120) NOT NULL,
  `amount` DECIMAL(10, 2) NOT NULL,
  `mode` ENUM('paymongo_live', 'sandbox') NOT NULL,
  `status` ENUM('pending', 'paid', 'failed') NOT NULL DEFAULT 'pending',
  `checkout_url` VARCHAR(500) NULL,
  `gateway_reference` VARCHAR(120) NULL,
  `failure_reason` VARCHAR(300) NULL,
  `gcash_mobile` VARCHAR(20) NULL,
  `paid_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`session_id`),
  UNIQUE KEY `uq_payment_sessions_idem` (`idempotency_key`),
  KEY `idx_payment_sessions_order` (`order_id`),
  CONSTRAINT `fk_payment_sessions_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`order_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_payment_sessions_amount` CHECK (`amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- PayMongo webhook events already processed (PayMongo may send the same event twice).
CREATE TABLE IF NOT EXISTS `paymongo_webhook_events` (
  `event_id` VARCHAR(120) NOT NULL,
  `received_at` DATETIME NOT NULL,
  PRIMARY KEY (`event_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 911 hand-off log (mobile dialer or desktop QR).
CREATE TABLE IF NOT EXISTS `emergency_dispatch_logs` (
  `log_id` VARCHAR(32) NOT NULL,
  `reference_code` VARCHAR(64) NOT NULL,
  `idempotency_key` VARCHAR(120) NOT NULL,
  `user_id` INT NOT NULL,
  `handoff_mode` ENUM('mobile_dialer', 'desktop_qr') NOT NULL,
  `barangay_name` VARCHAR(80) NOT NULL,
  `address_snapshot` VARCHAR(240) NOT NULL DEFAULT '',
  `latitude` DECIMAL(9, 6) NOT NULL,
  `longitude` DECIMAL(9, 6) NOT NULL,
  `logged_at` DATETIME NOT NULL,
  PRIMARY KEY (`log_id`),
  UNIQUE KEY `uq_emergency_dispatch_idem` (`idempotency_key`),
  KEY `idx_emergency_dispatch_logged` (`logged_at`),
  CONSTRAINT `fk_emergency_dispatch_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Last run time of background jobs (e.g. report auto-escalation every 15 minutes).
CREATE TABLE IF NOT EXISTS `system_jobs` (
  `job_name` VARCHAR(64) NOT NULL,
  `last_run_at` DATETIME NOT NULL,
  PRIMARY KEY (`job_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
