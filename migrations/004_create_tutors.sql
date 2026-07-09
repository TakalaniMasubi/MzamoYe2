-- Migration: 004_create_tutors
-- Description: Create tutors table (depends on users, schools)

CREATE TABLE IF NOT EXISTS tutors (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id         BIGINT UNSIGNED NOT NULL UNIQUE,
    school_id       BIGINT UNSIGNED NULL,
    qualifications  TEXT            NOT NULL,
    bio             TEXT            NULL,
    approved_at     DATETIME        NULL,
    approved_by     BIGINT UNSIGNED NULL,
    FOREIGN KEY (user_id)     REFERENCES users(id)   ON DELETE CASCADE,
    FOREIGN KEY (school_id)   REFERENCES schools(id) ON DELETE SET NULL,
    FOREIGN KEY (approved_by) REFERENCES users(id)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
