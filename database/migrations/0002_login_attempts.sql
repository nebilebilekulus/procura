-- Login throttling. Hashes only; no raw email or IP is retained in this table.
CREATE TABLE login_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  email_fingerprint CHAR(64) NOT NULL,
  ip_fingerprint CHAR(64) NOT NULL,
  attempted_at DATETIME NOT NULL,
  was_successful TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY ix_login_attempts_email_time (email_fingerprint, attempted_at),
  KEY ix_login_attempts_ip_time (ip_fingerprint, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
