-- Migration: 001_create_schools
-- Description: Create schools table (no FK dependencies)

CREATE TABLE IF NOT EXISTS schools (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(200)    NOT NULL,
    emis_number VARCHAR(20)     NULL UNIQUE,
    province    VARCHAR(50)     NOT NULL,
    district    VARCHAR(100)    NULL,
    address     TEXT            NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
