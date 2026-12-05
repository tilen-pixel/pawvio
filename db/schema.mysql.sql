-- Pawvio schema (MySQL 5.7+/MariaDB 10.3+)
CREATE TABLE IF NOT EXISTS events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME NOT NULL,
  visitor_id VARCHAR(64) NULL,
  type VARCHAR(32) NOT NULL,             -- click | lead | checkout | purchase
  event_id VARCHAR(64) NULL,
  order_id VARCHAR(32) NULL,
  market VARCHAR(8) NULL, breed VARCHAR(64) NULL,
  email_hash CHAR(64) NULL,
  fbc VARCHAR(255) NULL, fbp VARCHAR(255) NULL, gclid VARCHAR(255) NULL,
  utm_source VARCHAR(128) NULL, utm_medium VARCHAR(128) NULL, utm_campaign VARCHAR(128) NULL, utm_content VARCHAR(128) NULL, utm_term VARCHAR(128) NULL,
  page VARCHAR(255) NULL, consent TINYINT(1) NOT NULL DEFAULT 0,
  ip VARCHAR(64) NULL, user_agent VARCHAR(512) NULL,
  data TEXT NULL,
  KEY idx_visitor (visitor_id), KEY idx_order (order_id), KEY idx_type (type, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS orders (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id VARCHAR(32) NULL UNIQUE,
  created_at DATETIME NOT NULL, paid_at DATETIME NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'pending',   -- pending | paid
  visitor_id VARCHAR(64) NULL, email VARCHAR(255) NULL,
  market VARCHAR(8) NOT NULL, breed VARCHAR(64) NULL,
  amount INT NOT NULL, currency CHAR(3) NOT NULL,
  stripe_session_id VARCHAR(255) NULL UNIQUE, stripe_payment_intent VARCHAR(255) NULL,
  consent TINYINT(1) NOT NULL DEFAULT 0,
  fbc VARCHAR(255) NULL, fbp VARCHAR(255) NULL, gclid VARCHAR(255) NULL, utm TEXT NULL,
  ip VARCHAR(64) NULL, user_agent VARCHAR(512) NULL, page VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS jobs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME NOT NULL,
  channel VARCHAR(16) NOT NULL,          -- meta | klaviyo
  event_name VARCHAR(64) NOT NULL,
  event_id VARCHAR(64) NULL, order_id VARCHAR(32) NULL, visitor_id VARCHAR(64) NULL,
  payload MEDIUMTEXT NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'pending',  -- pending | sent | failed | dry_run
  attempts INT NOT NULL DEFAULT 0,
  next_attempt_at DATETIME NOT NULL,
  last_error TEXT NULL, response TEXT NULL, sent_at DATETIME NULL,
  UNIQUE KEY uniq_job (channel, event_name, event_id),
  KEY idx_due (status, next_attempt_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
