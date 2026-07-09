-- Migration: 003_create_students
-- Description: Create students table (depends on users, schools)

CREATE TABLE IF NOT EXISTS students (
    id                   BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id              BIGINT UNSIGNED NOT NULL UNIQUE,
    school_id            BIGINT UNSIGNED NULL,
    province             VARCHAR(50)     NOT NULL,
    grade                TINYINT UNSIGNED NOT NULL DEFAULT 12,
    subscription_tier    ENUM('free','premium','school') NOT NULL DEFAULT 'free',
    subscription_ends_at DATETIME        NULL,
    total_xp             INT UNSIGNED    NOT NULL DEFAULT 0,
    streak_days          SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    last_activity_date   DATE            NULL,
    FOREIGN KEY (user_id)   REFERENCES users(id)   ON DELETE CASCADE,
    FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE SET NULL,
    INDEX idx_school    (school_id),
    INDEX idx_xp        (total_xp DESC)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
