CREATE TABLE IF NOT EXISTS customer_accounts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, email VARCHAR(254) NOT NULL UNIQUE,
 password_hash VARCHAR(255) NOT NULL, verified_at DATETIME NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS customer_auth_tokens (
 token_hash CHAR(64) PRIMARY KEY, customer_id BIGINT UNSIGNED NOT NULL,
 purpose VARCHAR(16) NOT NULL, expires_at DATETIME NOT NULL,
 FOREIGN KEY(customer_id) REFERENCES customer_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS customer_cables (
 customer_id BIGINT UNSIGNED NOT NULL, serial_number VARCHAR(32) NOT NULL,
 status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
 requested_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(customer_id,serial_number),
 FOREIGN KEY(customer_id) REFERENCES customer_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS customer_rate_limits (
 bucket CHAR(64) PRIMARY KEY, attempts INT NOT NULL, expires_at DATETIME NOT NULL
) ENGINE=InnoDB;
