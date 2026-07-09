-- Migration: 002_create_users
-- Description: Create users table

CREATE TABLE IF NOT EXISTS users (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid            CHAR(36)         NOT NULL UNIQUE,
    full_name       VARCHAR(120)     NOT NULL,
    email           VARCHAR(255)     NOT NULL UNIQUE,
    password_hash   VARCHAR(255)     NOT NULL,
    role            ENUM('student','tutor','parent','school_admin','super_admin') NOT NULL,
    status          ENUM('pending','active','suspended','deleted') NOT NULL DEFAULT 'pending',
    two_fa_enabled  TINYINT(1)       NOT NULL DEFAULT 0,
    two_fa_secret   VARCHAR(64)      NULL,
    preferred_lang  VARCHAR(10)      NOT NULL DEFAULT 'en',
    login_attempts  TINYINT UNSIGNED NOT NULL DEFAULT 0,
    locked_until    DATETIME         NULL,
    last_login_at   DATETIME         NULL,
    last_login_ip   VARCHAR(45)      NULL,
    created_at      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at      DATETIME         NULL,
    INDEX idx_email        (email),
    INDEX idx_role_status  (role, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
