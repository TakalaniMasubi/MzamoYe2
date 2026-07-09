# Design Document: Mzamo Education Platform

## Overview

Mzamo is a CAPS-aligned Grade 12 online learning platform serving South African students, tutors, parents, school administrators, and platform super-administrators. The system delivers structured lessons, formative quizzes, summative NSC-style exams, an AI tutoring assistant, gamification, payments, real-time communication, and rich analytics — all from a single, cohesive PHP 8.2+ MVC web application.

**Core design goals:**
- Correctness over convenience — every access control decision is enforced server-side, never client-side only.
- Scale from launch to millions — Redis caching, paginated queries, and a stateless API keep the architecture horizontally scalable.
- South African context-first — ZAR pricing, POPIA compliance, low-bandwidth optimisation, and all 11 official CAPS language subjects are first-class concerns.
- Maintainability — strict MVC separation, versioned REST API, and Docker-based development lower the barrier for future contributors.

### Key Design Decisions

| Decision | Choice | Rationale |
|---|---|---|
| Backend language | PHP 8.2+ | Matches existing Takalani stack; strong hosting availability in SA |
| ORM / DB access | PDO with parameterised queries (no ORM) | Full SQL control; no injection risk; no ORM overhead |
| Session storage | Redis | Fast invalidation; supports multi-process PHP-FPM |
| Cache layer | Redis | Sub-millisecond reads; TTL-based invalidation |
| Frontend CSS | Bootstrap 5 | Rapid, accessible UI; mobile-first for low-bandwidth users |
| AI provider | OpenAI-compatible HTTP API (swappable) | Decoupled via AIService interface |
| Payment gateways | PayFast + Peach Payments | Dominant SA gateways; both support ITN webhooks |
| Containerisation | Docker Compose (PHP-FPM + Nginx + MySQL + Redis) | Single-command local dev parity with production |


---

## Architecture

### High-Level Architecture

```
┌─────────────────────────────────────────────────────────────┐
│                        Browser / Client                      │
│           Bootstrap 5 SPA-lite (HTML + AJAX/Fetch)          │
└────────────────────────┬────────────────────────────────────┘
                         │ HTTPS (TLS 1.2+)
┌────────────────────────▼────────────────────────────────────┐
│                      Nginx (reverse proxy)                   │
│          Static assets · SSL termination · Rate limiting     │
└────────────────────────┬────────────────────────────────────┘
                         │ FastCGI
┌────────────────────────▼────────────────────────────────────┐
│                     PHP-FPM (8.2+)                           │
│  ┌──────────┐  ┌───────────┐  ┌─────────┐  ┌────────────┐  │
│  │  Router  │→ │Middleware │→ │Controller│→ │  Service   │  │
│  └──────────┘  └───────────┘  └─────────┘  └──────┬─────┘  │
│                                                     │        │
│  ┌─────────────────────────────────────────────────▼──────┐ │
│  │  Models  (PDO / MySQL)   │   Helpers   │   Views (PHP)  │ │
│  └────────────────────────────────────────────────────────┘ │
└──────────────────┬──────────────────────┬───────────────────┘
                   │                      │
     ┌─────────────▼──────┐   ┌───────────▼──────────────┐
     │   MySQL 8.0+        │   │   Redis 7.x               │
     │  (persistent data)  │   │  (sessions · cache · pub) │
     └────────────────────┘   └──────────────────────────┘
```

### Docker Compose Stack

```yaml
# docker-compose.yml (summary)
services:
  nginx:      # Nginx 1.25 — reverse proxy, static files
  php:        # PHP 8.2-FPM — application server
  mysql:      # MySQL 8.0 — relational database
  redis:      # Redis 7 — session store + cache
  mailpit:    # (dev only) SMTP catcher for email testing
```


### MVC Directory Layout

```
mzamo/
├── app/
│   ├── Controllers/          # HTTP request handlers (one per feature domain)
│   │   ├── Auth/
│   │   ├── Student/
│   │   ├── Tutor/
│   │   ├── Parent/
│   │   ├── SchoolAdmin/
│   │   ├── SuperAdmin/
│   │   ├── Api/V1/           # REST API controllers
│   │   └── ...
│   ├── Models/               # PDO-backed domain models
│   ├── Services/             # Business logic (stateless)
│   │   ├── AuthService.php
│   │   ├── QuizService.php
│   │   ├── GamificationService.php
│   │   ├── AIService.php
│   │   ├── PaymentService.php
│   │   ├── NotificationService.php
│   │   └── ...
│   ├── Middleware/           # RBAC, CSRF, rate-limit, session guards
│   ├── Helpers/              # Pure utility functions (no side effects)
│   └── Views/                # PHP templates organised by role
│       ├── layouts/
│       ├── student/
│       ├── tutor/
│       ├── parent/
│       ├── school_admin/
│       ├── super_admin/
│       └── shared/
├── routes/
│   ├── web.php               # Server-rendered page routes
│   └── api.php               # /api/v1/* REST routes
├── config/
│   ├── app.php
│   ├── database.php
│   ├── redis.php
│   ├── payments.php
│   └── ai.php
├── public/                   # Nginx document root
│   ├── index.php             # Front controller
│   ├── assets/               # CSS, JS, images (versioned filenames)
│   └── uploads/              # User-uploaded files (nginx protected path)
├── storage/
│   ├── logs/
│   ├── cache/
│   └── uploads/              # Symlinked from public/uploads
├── migrations/               # Versioned SQL migration files
├── tests/
│   ├── Unit/
│   ├── Integration/
│   └── Property/             # PBT tests (PHPUnit + property strategies)
└── docker/
    ├── nginx/
    ├── php/
    └── mysql/
```


### Request Lifecycle

```
1. Browser → Nginx (TLS termination, static file serving)
2. Nginx → PHP-FPM via FastCGI
3. public/index.php → Bootstrap application (DI container, env config)
4. Router → matches URI + method → resolves Controller + action
5. Middleware stack (ordered):
   a. RateLimitMiddleware   — enforce 100 req/IP/min via Redis
   b. SessionMiddleware     — load/validate Redis session
   c. AuthMiddleware        — require authenticated session
   d. RBACMiddleware        — verify role permission for route
   e. CsrfMiddleware        — validate CSRF token on POST/PUT/DELETE
6. Controller → delegates to Service(s)
7. Service → reads/writes Model(s) → PDO → MySQL
8. Service → reads/writes cache → Redis
9. Controller → returns JSON (API) or renders View (web)
10. Audit events written asynchronously (Redis queue → worker)
```


---

## Components and Interfaces

### Middleware Stack

| Middleware | Purpose | Applies To |
|---|---|---|
| `RateLimitMiddleware` | Redis sliding-window 100 req/IP/min; returns 429 | All routes |
| `SessionMiddleware` | Load PHP session from Redis; set `$_SESSION` | All routes |
| `AuthMiddleware` | Reject unauthenticated requests (redirect/401) | Protected routes |
| `RBACMiddleware` | Check `role_permissions` table; return 403 on mismatch | Protected routes |
| `CsrfMiddleware` | Validate `_csrf_token` on mutating requests | Web POST/PUT/DELETE |
| `TwoFactorMiddleware` | Enforce 2FA completion before session is fully active | Post-login routes |
| `SubscriptionMiddleware` | Enforce tier-based feature access | Premium/School routes |

### Service Layer Interfaces

```php
interface AuthServiceInterface {
    public function register(array $data): User;
    public function login(string $email, string $password): SessionToken;
    public function verifyOtp(int $userId, string $otp): bool;
    public function resetPassword(string $token, string $newPassword): bool;
    public function logout(string $sessionId): void;
}

interface QuizServiceInterface {
    public function startAttempt(int $studentId, int $quizId): QuizAttempt;
    public function submitAnswer(int $attemptId, int $questionId, mixed $answer): void;
    public function submitQuiz(int $attemptId): QuizResult;
    public function calculateScore(QuizAttempt $attempt): float; // (correct/total)*100
}

interface GamificationServiceInterface {
    public function awardXp(int $studentId, string $event, int $xp): void;
    public function checkAndAwardBadges(int $studentId): array; // returns newly awarded badges
    public function updateLeaderboards(int $studentId): void;
    public function generateCertificate(int $studentId, int $xpThreshold): ?Certificate;
}

interface AIServiceInterface {
    public function ask(int $studentId, string $question, string $subjectContext): AIResponse;
    public function rateResponse(int $interactionId, int $rating): void;
}

interface PaymentServiceInterface {
    public function initiatePayment(int $userId, string $tier, string $gateway): PaymentSession;
    public function handleWebhook(string $gateway, array $payload): void;
    public function cancelSubscription(int $userId): void;
    public function generateInvoice(int $paymentId): string; // returns PDF path
}

interface NotificationServiceInterface {
    public function send(int $userId, string $type, array $data): void;
    public function broadcast(string $message): void; // Super_Admin only
}
```


---

## Data Models

### Entity Relationship Overview

```
users ──< students
users ──< tutors
users ──< parents
users ──< school_admins
parents >──< students          (parent_students pivot)
schools ──< school_admins
schools ──< students
subjects ──< lessons
subjects ──< quizzes
subjects ──< resources
lessons ──< resources (lesson_resources pivot)
quizzes ──< questions
questions ──< question_options
students >──< quizzes           (quiz_attempts)
quiz_attempts ──< attempt_answers
students >──< subjects          (student_subjects pivot)
students ──< xp_events
students ──< badge_awards
students ──< certificates
students ──< exam_submissions
exams ──< exam_questions
exam_submissions ──< exam_answers
payments ──< users
messages ──< users (sender/recipient)
forum_posts ──< subjects
forum_posts ──< forum_replies
notifications ──< users
audit_logs ──< users
ai_interactions ──< students
study_groups >──< students
```


### Database Schema

#### `users`
```sql
CREATE TABLE users (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid            CHAR(36)         NOT NULL UNIQUE,
    full_name       VARCHAR(120)     NOT NULL,
    email           VARCHAR(255)     NOT NULL UNIQUE,
    password_hash   VARCHAR(255)     NOT NULL,           -- bcrypt cost 12+
    role            ENUM('student','tutor','parent','school_admin','super_admin') NOT NULL,
    status          ENUM('pending','active','suspended','deleted') NOT NULL DEFAULT 'pending',
    two_fa_enabled  TINYINT(1)       NOT NULL DEFAULT 0,
    two_fa_secret   VARCHAR(64)      NULL,               -- encrypted at rest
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
```

#### `students`
```sql
CREATE TABLE students (
    id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id             BIGINT UNSIGNED NOT NULL UNIQUE,
    school_id           BIGINT UNSIGNED NULL,
    province            VARCHAR(50)     NOT NULL,
    grade               TINYINT UNSIGNED NOT NULL DEFAULT 12,
    subscription_tier   ENUM('free','premium','school') NOT NULL DEFAULT 'free',
    subscription_ends_at DATETIME NULL,
    total_xp            INT UNSIGNED    NOT NULL DEFAULT 0,
    streak_days         SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    last_activity_date  DATE            NULL,
    FOREIGN KEY (user_id)   REFERENCES users(id)   ON DELETE CASCADE,
    FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE SET NULL,
    INDEX idx_school    (school_id),
    INDEX idx_xp        (total_xp DESC)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

#### `tutors`
```sql
CREATE TABLE tutors (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id         BIGINT UNSIGNED NOT NULL UNIQUE,
    school_id       BIGINT UNSIGNED NULL,
    qualifications  TEXT            NOT NULL,
    bio             TEXT            NULL,
    approved_at     DATETIME        NULL,
    approved_by     BIGINT UNSIGNED NULL,
    FOREIGN KEY (user_id)      REFERENCES users(id)  ON DELETE CASCADE,
    FOREIGN KEY (school_id)    REFERENCES schools(id) ON DELETE SET NULL,
    FOREIGN KEY (approved_by)  REFERENCES users(id)  ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

#### `parents`
```sql
CREATE TABLE parents (
    id      BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL UNIQUE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE parent_students (
    parent_id   BIGINT UNSIGNED NOT NULL,
    student_id  BIGINT UNSIGNED NOT NULL,
    linked_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (parent_id, student_id),
    FOREIGN KEY (parent_id)  REFERENCES parents(id)  ON DELETE CASCADE,
    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
) ENGINE=InnoDB;
```


#### `schools`
```sql
CREATE TABLE schools (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(200)    NOT NULL,
    emis_number VARCHAR(20)     NULL UNIQUE,   -- DBE school identifier
    province    VARCHAR(50)     NOT NULL,
    district    VARCHAR(100)    NULL,
    address     TEXT            NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

#### `subjects`
```sql
CREATE TABLE subjects (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code        VARCHAR(20)     NOT NULL UNIQUE,  -- e.g. MATH, LFSC
    name        VARCHAR(100)    NOT NULL,
    group_name  VARCHAR(100)    NOT NULL,          -- Sciences, Commerce, etc.
    language    VARCHAR(50)     NULL,              -- for language subjects
    is_active   TINYINT(1)      NOT NULL DEFAULT 1,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE student_subjects (
    student_id  BIGINT UNSIGNED NOT NULL,
    subject_id  BIGINT UNSIGNED NOT NULL,
    enrolled_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (student_id, subject_id),
    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
    FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE tutor_subjects (
    tutor_id    BIGINT UNSIGNED NOT NULL,
    subject_id  BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (tutor_id, subject_id),
    FOREIGN KEY (tutor_id)   REFERENCES tutors(id)   ON DELETE CASCADE,
    FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE
) ENGINE=InnoDB;
```

#### `lessons`
```sql
CREATE TABLE lessons (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    subject_id      BIGINT UNSIGNED NOT NULL,
    tutor_id        BIGINT UNSIGNED NOT NULL,
    title           VARCHAR(255)    NOT NULL,
    body            LONGTEXT        NOT NULL,   -- HTML from rich-text editor
    topic           VARCHAR(200)    NULL,       -- CAPS topic tag
    difficulty      ENUM('beginner','intermediate','advanced') NOT NULL DEFAULT 'intermediate',
    xp_value        SMALLINT UNSIGNED NOT NULL DEFAULT 10,
    status          ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
    word_count      INT UNSIGNED    NOT NULL DEFAULT 0,
    view_count      INT UNSIGNED    NOT NULL DEFAULT 0,
    published_at    DATETIME        NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (subject_id) REFERENCES subjects(id),
    FOREIGN KEY (tutor_id)   REFERENCES tutors(id),
    INDEX idx_subject_status (subject_id, status),
    INDEX idx_topic          (topic),
    FULLTEXT idx_ft_title_body (title, body)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE lesson_drafts (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    lesson_id   BIGINT UNSIGNED NOT NULL,
    body        LONGTEXT        NOT NULL,
    saved_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (lesson_id) REFERENCES lessons(id) ON DELETE CASCADE,
    INDEX idx_lesson_saved (lesson_id, saved_at DESC)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE lesson_progress (
    student_id  BIGINT UNSIGNED NOT NULL,
    lesson_id   BIGINT UNSIGNED NOT NULL,
    started_at  DATETIME        NOT NULL,
    completed_at DATETIME       NULL,
    progress_pct TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (student_id, lesson_id),
    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
    FOREIGN KEY (lesson_id)  REFERENCES lessons(id)  ON DELETE CASCADE
) ENGINE=InnoDB;
```


#### `quizzes` and `questions`
```sql
CREATE TABLE quizzes (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    subject_id      BIGINT UNSIGNED NOT NULL,
    lesson_id       BIGINT UNSIGNED NULL,
    tutor_id        BIGINT UNSIGNED NOT NULL,
    title           VARCHAR(255)    NOT NULL,
    description     TEXT            NULL,
    xp_value        SMALLINT UNSIGNED NOT NULL DEFAULT 20,
    pass_mark       TINYINT UNSIGNED NOT NULL DEFAULT 50,  -- percentage
    max_attempts    TINYINT UNSIGNED NOT NULL DEFAULT 3,
    time_limit_mins SMALLINT UNSIGNED NULL,                -- NULL = untimed
    shuffle_questions TINYINT(1)    NOT NULL DEFAULT 1,
    shuffle_options   TINYINT(1)    NOT NULL DEFAULT 1,
    review_mode     TINYINT(1)      NOT NULL DEFAULT 0,
    status          ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (subject_id) REFERENCES subjects(id),
    FOREIGN KEY (lesson_id)  REFERENCES lessons(id)  ON DELETE SET NULL,
    FOREIGN KEY (tutor_id)   REFERENCES tutors(id),
    INDEX idx_subject_lesson (subject_id, lesson_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE questions (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    quiz_id     BIGINT UNSIGNED NOT NULL,
    body        TEXT            NOT NULL,
    type        ENUM('mcq_single','mcq_multi','true_false','short_answer','fill_blank') NOT NULL,
    explanation TEXT            NULL,
    marks       TINYINT UNSIGNED NOT NULL DEFAULT 1,
    sort_order  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (quiz_id) REFERENCES quizzes(id) ON DELETE CASCADE,
    INDEX idx_quiz (quiz_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE question_options (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    question_id BIGINT UNSIGNED NOT NULL,
    body        TEXT            NOT NULL,
    is_correct  TINYINT(1)      NOT NULL DEFAULT 0,
    sort_order  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (question_id) REFERENCES questions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE quiz_attempts (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id      BIGINT UNSIGNED NOT NULL,
    quiz_id         BIGINT UNSIGNED NOT NULL,
    started_at      DATETIME        NOT NULL,
    submitted_at    DATETIME        NULL,
    score           DECIMAL(5,2)    NULL,       -- 0.00–100.00
    passed          TINYINT(1)      NULL,
    attempt_number  TINYINT UNSIGNED NOT NULL DEFAULT 1,
    FOREIGN KEY (student_id) REFERENCES students(id),
    FOREIGN KEY (quiz_id)    REFERENCES quizzes(id),
    INDEX idx_student_quiz (student_id, quiz_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE attempt_answers (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    attempt_id      BIGINT UNSIGNED NOT NULL,
    question_id     BIGINT UNSIGNED NOT NULL,
    selected_options JSON           NULL,   -- array of question_option IDs
    text_answer     TEXT            NULL,   -- for short_answer / fill_blank
    is_correct      TINYINT(1)      NULL,   -- NULL until graded
    FOREIGN KEY (attempt_id)  REFERENCES quiz_attempts(id) ON DELETE CASCADE,
    FOREIGN KEY (question_id) REFERENCES questions(id),
    INDEX idx_attempt (attempt_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```


#### `exams`
```sql
CREATE TABLE exams (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    subject_id      BIGINT UNSIGNED NOT NULL,
    tutor_id        BIGINT UNSIGNED NOT NULL,
    title           VARCHAR(255)    NOT NULL,
    year            YEAR            NOT NULL,
    paper_number    TINYINT UNSIGNED NOT NULL DEFAULT 1,
    duration_mins   SMALLINT UNSIGNED NOT NULL DEFAULT 180,
    total_marks     SMALLINT UNSIGNED NOT NULL DEFAULT 150,
    status          ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
    FOREIGN KEY (subject_id) REFERENCES subjects(id),
    FOREIGN KEY (tutor_id)   REFERENCES tutors(id),
    INDEX idx_subject_year (subject_id, year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE exam_questions (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    exam_id         BIGINT UNSIGNED NOT NULL,
    section         VARCHAR(50)     NOT NULL,   -- e.g. "Section A"
    body            TEXT            NOT NULL,
    type            ENUM('mcq_single','fill_blank','essay','structured') NOT NULL,
    marks           SMALLINT UNSIGNED NOT NULL,
    sort_order      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (exam_id) REFERENCES exams(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE exam_submissions (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id      BIGINT UNSIGNED NOT NULL,
    exam_id         BIGINT UNSIGNED NOT NULL,
    started_at      DATETIME        NOT NULL,
    submitted_at    DATETIME        NULL,
    total_score     DECIMAL(6,2)    NULL,
    auto_score      DECIMAL(6,2)    NULL,
    manual_score    DECIMAL(6,2)    NULL,
    graded_by       BIGINT UNSIGNED NULL,
    graded_at       DATETIME        NULL,
    tab_switches    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    attempt_number  TINYINT UNSIGNED NOT NULL DEFAULT 1,
    FOREIGN KEY (student_id) REFERENCES students(id),
    FOREIGN KEY (exam_id)    REFERENCES exams(id),
    FOREIGN KEY (graded_by)  REFERENCES tutors(id) ON DELETE SET NULL,
    INDEX idx_student_exam   (student_id, exam_id),
    INDEX idx_pending_grading (graded_at, graded_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE exam_answers (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    submission_id   BIGINT UNSIGNED NOT NULL,
    question_id     BIGINT UNSIGNED NOT NULL,
    answer_text     MEDIUMTEXT      NULL,
    selected_option BIGINT UNSIGNED NULL,
    auto_marks      DECIMAL(5,2)    NULL,
    manual_marks    DECIMAL(5,2)    NULL,
    tutor_feedback  TEXT            NULL,
    FOREIGN KEY (submission_id) REFERENCES exam_submissions(id) ON DELETE CASCADE,
    FOREIGN KEY (question_id)   REFERENCES exam_questions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

#### `resources`
```sql
CREATE TABLE resources (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    subject_id      BIGINT UNSIGNED NOT NULL,
    tutor_id        BIGINT UNSIGNED NOT NULL,
    title           VARCHAR(255)    NOT NULL,
    description     TEXT            NULL,
    file_path       VARCHAR(500)    NOT NULL,  -- relative to storage root
    file_type       ENUM('pdf','mp4','mp3','png','jpg','svg') NOT NULL,
    file_size_bytes BIGINT UNSIGNED NOT NULL,
    topic           VARCHAR(200)    NULL,
    difficulty      ENUM('beginner','intermediate','advanced') NULL,
    tier_access     ENUM('free','premium') NOT NULL DEFAULT 'free',
    version         TINYINT UNSIGNED NOT NULL DEFAULT 1,
    parent_id       BIGINT UNSIGNED NULL,     -- previous version
    view_count      INT UNSIGNED    NOT NULL DEFAULT 0,
    download_count  INT UNSIGNED    NOT NULL DEFAULT 0,
    virus_scanned   TINYINT(1)      NOT NULL DEFAULT 0,
    is_current      TINYINT(1)      NOT NULL DEFAULT 1,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (subject_id) REFERENCES subjects(id),
    FOREIGN KEY (tutor_id)   REFERENCES tutors(id),
    FOREIGN KEY (parent_id)  REFERENCES resources(id) ON DELETE SET NULL,
    INDEX idx_subject_type  (subject_id, file_type),
    INDEX idx_tier          (tier_access),
    FULLTEXT idx_ft_title   (title, description)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```


#### Gamification Tables
```sql
CREATE TABLE xp_events (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id  BIGINT UNSIGNED NOT NULL,
    event_type  ENUM('lesson_complete','quiz_pass','exam_complete','forum_answer','daily_streak','manual') NOT NULL,
    reference_id BIGINT UNSIGNED NULL,   -- lesson_id / quiz_id / etc.
    xp_awarded  SMALLINT UNSIGNED NOT NULL,
    earned_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
    INDEX idx_student_date (student_id, earned_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE badges (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code        VARCHAR(50)     NOT NULL UNIQUE,
    name        VARCHAR(100)    NOT NULL,
    description TEXT            NOT NULL,
    icon_path   VARCHAR(255)    NULL,
    criteria    JSON            NOT NULL   -- e.g. {"event":"quiz_pass","count":10}
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE badge_awards (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id  BIGINT UNSIGNED NOT NULL,
    badge_id    BIGINT UNSIGNED NOT NULL,
    awarded_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY  uq_student_badge (student_id, badge_id),
    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
    FOREIGN KEY (badge_id)   REFERENCES badges(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE certificates (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id      BIGINT UNSIGNED NOT NULL,
    title           VARCHAR(200)    NOT NULL,
    xp_at_issue     INT UNSIGNED    NOT NULL,
    file_path       VARCHAR(500)    NOT NULL,
    issued_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE leaderboard_snapshots (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    scope       ENUM('class','school','national') NOT NULL,
    scope_id    BIGINT UNSIGNED NULL,   -- class/school ID; NULL for national
    student_id  BIGINT UNSIGNED NOT NULL,
    rank_position MEDIUMINT UNSIGNED NOT NULL,
    total_xp    INT UNSIGNED    NOT NULL,
    snapshot_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
    INDEX idx_scope_snap (scope, scope_id, snapshot_at DESC)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

#### Payments
```sql
CREATE TABLE payments (
    id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id             BIGINT UNSIGNED NOT NULL,
    gateway             ENUM('payfast','peach_payments') NOT NULL,
    gateway_reference   VARCHAR(100)    NOT NULL,
    amount_cents        INT UNSIGNED    NOT NULL,   -- ZAR cents
    tier                ENUM('premium','school') NOT NULL,
    billing_cycle       ENUM('monthly','annual') NOT NULL,
    status              ENUM('pending','completed','failed','refunded') NOT NULL DEFAULT 'pending',
    invoice_path        VARCHAR(500)    NULL,
    created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at        DATETIME        NULL,
    FOREIGN KEY (user_id) REFERENCES users(id),
    INDEX idx_user      (user_id),
    INDEX idx_gateway_ref (gateway, gateway_reference)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```


#### Communication Tables
```sql
CREATE TABLE messages (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sender_id   BIGINT UNSIGNED NOT NULL,
    recipient_id BIGINT UNSIGNED NOT NULL,
    subject     VARCHAR(255)    NULL,
    body        TEXT            NOT NULL,
    read_at     DATETIME        NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (sender_id)    REFERENCES users(id),
    FOREIGN KEY (recipient_id) REFERENCES users(id),
    INDEX idx_recipient (recipient_id, read_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE forum_posts (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    subject_id  BIGINT UNSIGNED NOT NULL,
    author_id   BIGINT UNSIGNED NOT NULL,
    title       VARCHAR(255)    NOT NULL,
    body        TEXT            NOT NULL,
    upvotes     INT UNSIGNED    NOT NULL DEFAULT 0,
    flag_count  TINYINT UNSIGNED NOT NULL DEFAULT 0,
    is_hidden   TINYINT(1)      NOT NULL DEFAULT 0,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (subject_id) REFERENCES subjects(id),
    FOREIGN KEY (author_id)  REFERENCES users(id),
    INDEX idx_subject_hidden (subject_id, is_hidden),
    FULLTEXT idx_ft_body (title, body)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE forum_replies (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    post_id     BIGINT UNSIGNED NOT NULL,
    author_id   BIGINT UNSIGNED NOT NULL,
    body        TEXT            NOT NULL,
    upvotes     INT UNSIGNED    NOT NULL DEFAULT 0,
    flag_count  TINYINT UNSIGNED NOT NULL DEFAULT 0,
    is_hidden   TINYINT(1)      NOT NULL DEFAULT 0,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (post_id)    REFERENCES forum_posts(id) ON DELETE CASCADE,
    FOREIGN KEY (author_id)  REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE notifications (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     BIGINT UNSIGNED NOT NULL,
    type        VARCHAR(60)     NOT NULL,   -- e.g. 'exam_deadline', 'badge_awarded'
    data        JSON            NOT NULL,
    read_at     DATETIME        NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_user_unread (user_id, read_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

#### Audit & AI
```sql
CREATE TABLE audit_logs (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     BIGINT UNSIGNED NULL,
    event       VARCHAR(80)     NOT NULL,
    ip_address  VARCHAR(45)     NOT NULL,
    user_agent  VARCHAR(300)    NULL,
    detail      JSON            NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user_event (user_id, event),
    INDEX idx_created    (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE ai_interactions (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id      BIGINT UNSIGNED NOT NULL,
    subject_context VARCHAR(100)    NULL,
    question        TEXT            NOT NULL,
    response        TEXT            NOT NULL,
    rating          TINYINT UNSIGNED NULL,   -- 1-5; NULL = not rated
    flagged         TINYINT(1)      NOT NULL DEFAULT 0,
    tokens_used     SMALLINT UNSIGNED NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
    INDEX idx_student_date (student_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

#### RBAC
```sql
CREATE TABLE roles (
    id      TINYINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name    VARCHAR(30) NOT NULL UNIQUE   -- matches users.role ENUM
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE permissions (
    id      SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code    VARCHAR(80) NOT NULL UNIQUE   -- e.g. 'lesson:create', 'user:delete'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE role_permissions (
    role_id         TINYINT UNSIGNED  NOT NULL,
    permission_id   SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (role_id, permission_id),
    FOREIGN KEY (role_id)       REFERENCES roles(id),
    FOREIGN KEY (permission_id) REFERENCES permissions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```


---

## API Design

### Response Envelope Standard

All `/api/v1/*` endpoints return a consistent JSON envelope:

```json
{
  "success": true,
  "data": { ... },
  "meta": { "page": 1, "per_page": 50, "total": 120 },
  "message": null,
  "errors": null
}
```

Error responses:
```json
{
  "success": false,
  "data": null,
  "meta": null,
  "message": "Validation failed",
  "errors": { "email": ["Email already exists"] }
}
```

### Key Endpoints

#### Authentication
| Method | Endpoint | Description | Roles |
|---|---|---|---|
| POST | `/api/v1/auth/register` | Register new user | Public |
| POST | `/api/v1/auth/login` | Login, returns session token | Public |
| POST | `/api/v1/auth/verify-otp` | Submit 2FA OTP | Public |
| POST | `/api/v1/auth/logout` | Invalidate session | Auth |
| POST | `/api/v1/auth/forgot-password` | Request OTP reset link | Public |
| POST | `/api/v1/auth/reset-password` | Reset password with OTP | Public |
| GET  | `/api/v1/auth/me` | Current user profile | Auth |

#### Students & Dashboard
| Method | Endpoint | Description | Roles |
|---|---|---|---|
| GET  | `/api/v1/students/dashboard` | Dashboard data | Student |
| GET  | `/api/v1/students/{id}/progress` | XP, badges, subject progress | Student, Parent, School_Admin |
| GET  | `/api/v1/students/{id}/xp-history` | XP timeline | Student |

#### Lessons
| Method | Endpoint | Description | Roles |
|---|---|---|---|
| GET  | `/api/v1/lessons` | List lessons (paginated, filterable) | Auth |
| GET  | `/api/v1/lessons/{id}` | Lesson detail | Auth |
| POST | `/api/v1/lessons` | Create lesson | Tutor |
| PUT  | `/api/v1/lessons/{id}` | Update lesson | Tutor |
| POST | `/api/v1/lessons/{id}/progress` | Record lesson progress | Student |

#### Quizzes
| Method | Endpoint | Description | Roles |
|---|---|---|---|
| GET  | `/api/v1/quizzes/{id}` | Quiz metadata | Auth |
| POST | `/api/v1/quizzes/{id}/attempt` | Start quiz attempt | Student |
| PUT  | `/api/v1/quizzes/attempts/{attemptId}/answer` | Submit answer | Student |
| POST | `/api/v1/quizzes/attempts/{attemptId}/submit` | Submit quiz | Student |
| GET  | `/api/v1/quizzes/attempts/{attemptId}/result` | View result | Student, Tutor |

#### Exams
| Method | Endpoint | Description | Roles |
|---|---|---|---|
| POST | `/api/v1/exams/{id}/start` | Start exam session | Student |
| PUT  | `/api/v1/exams/submissions/{id}/answer` | Submit answer | Student |
| POST | `/api/v1/exams/submissions/{id}/submit` | Submit exam | Student |
| PUT  | `/api/v1/exams/submissions/{id}/grade` | Grade manual questions | Tutor |

#### Mzamo AI
| Method | Endpoint | Description | Roles |
|---|---|---|---|
| POST | `/api/v1/ai/ask` | Ask AI question | Student (Premium/School) |
| POST | `/api/v1/ai/interactions/{id}/rate` | Rate AI response | Student |

#### Resources
| Method | Endpoint | Description | Roles |
|---|---|---|---|
| GET  | `/api/v1/resources` | Search/filter resources | Auth |
| POST | `/api/v1/resources` | Upload resource | Tutor |
| GET  | `/api/v1/resources/{id}/download` | Download resource | Auth |

#### Payments
| Method | Endpoint | Description | Roles |
|---|---|---|---|
| POST | `/api/v1/payments/initiate` | Start payment session | Auth |
| POST | `/api/v1/payments/webhook/payfast` | PayFast ITN webhook | System |
| POST | `/api/v1/payments/webhook/peach` | Peach Payments webhook | System |
| GET  | `/api/v1/payments/{id}/invoice` | Download invoice PDF | Auth |
| POST | `/api/v1/payments/cancel` | Cancel subscription | Auth |

#### Admin
| Method | Endpoint | Description | Roles |
|---|---|---|---|
| GET  | `/api/v1/admin/analytics` | Platform analytics | Super_Admin |
| GET  | `/api/v1/admin/school/{id}/analytics` | School analytics | School_Admin |
| POST | `/api/v1/admin/users/{id}/role` | Change user role | Super_Admin |
| POST | `/api/v1/admin/subscriptions/override` | Manual subscription override | Super_Admin |
| GET  | `/api/v1/health` | Health check | Public |


---

## Frontend Architecture

### View Layout Strategy

All views extend a role-specific base layout. Bootstrap 5 provides the CSS framework; custom SCSS extends it for Mzamo branding.

```
Views/
├── layouts/
│   ├── base.php          # HTML shell, CDN assets, CSRF meta tag
│   ├── student.php       # Sidebar nav + top bar for Students
│   ├── tutor.php         # Tutor dashboard chrome
│   ├── parent.php        # Parent dashboard chrome
│   ├── school_admin.php  # School Admin chrome
│   └── super_admin.php   # Super Admin chrome
├── student/
│   ├── dashboard.php
│   ├── lesson-view.php
│   ├── quiz-attempt.php
│   ├── exam-attempt.php
│   ├── ai-chat.php
│   ├── resources.php
│   ├── leaderboard.php
│   └── profile.php
├── tutor/
│   ├── dashboard.php
│   ├── lesson-editor.php   # Rich text editor (TipTap/Quill + LaTeX)
│   ├── quiz-builder.php
│   ├── marking.php
│   └── analytics.php
├── shared/
│   ├── notifications.php
│   ├── messages.php
│   ├── forum.php
│   └── subscription-upgrade.php
```

### JavaScript Architecture

No SPA framework. Pages use progressive enhancement:
- **Alpine.js** (lightweight) for reactive UI components (quiz timer, XP counter animation, notification badge).
- **Fetch API** for AJAX calls to `/api/v1/*` endpoints.
- CSRF token embedded in a `<meta name="csrf-token">` tag, read by all Fetch calls.
- **Quiz timer**: JavaScript countdown that POSTs to `/api/v1/quizzes/attempts/{id}/submit` on zero.
- **Lesson progress**: IntersectionObserver + scroll event updates progress via debounced PATCH.

### Bootstrap 5 Component Usage

| Feature | Bootstrap Components |
|---|---|
| Dashboard cards | `card`, `card-deck`, progress bars |
| Quiz attempt | `form`, `btn-group`, `modal` (confirm submit) |
| Leaderboard | `table-responsive`, `badge` |
| Gamification animation | Custom CSS keyframes over Bootstrap `badge` + `toast` |
| Resource library | `list-group`, `offcanvas` filter panel |
| Notifications | `dropdown`, `toast` container |


---

## Security Design

### RBAC Model

Permissions are stored in `role_permissions` and loaded into Redis at application boot (TTL 10 min). The `RBACMiddleware` resolves the permission code for each route from a route → permission mapping table and performs a set-lookup.

```
Route permission map (config/rbac.php):
[
  'POST /api/v1/lessons'          => 'lesson:create',
  'PUT /api/v1/lessons/{id}'      => 'lesson:update',
  'DELETE /api/v1/lessons/{id}'   => 'lesson:delete',
  'GET /api/v1/admin/analytics'   => 'analytics:platform_view',
  ...
]
```

Role hierarchy for permission inheritance:
```
super_admin → inherits all
school_admin → inherits tutor + parent + student (scoped to own school)
tutor → inherits student (content creation + marking)
parent → read-only view of linked student data
student → learning actions only
```

School_Admin's write operations are additionally scoped by the `RBACMiddleware` checking `tutors.school_id = auth_user.school_id` for resource mutations.

### Authentication Security

| Concern | Implementation |
|---|---|
| Password hashing | `password_hash($pass, PASSWORD_BCRYPT, ['cost' => 12])` |
| Session storage | Redis with 60-minute TTL; key = `sess:{session_id}` |
| Session fixation | Regenerate session ID on login (`session_regenerate_id(true)`) |
| Brute force | 5 failed attempts → 30-min lockout; recorded in `audit_logs` |
| 2FA | TOTP OTP sent to registered email; 5-minute validity window |
| Password reset | Single-use token (SHA-256), stored hashed in DB, 30-min TTL |
| Sensitive data at rest | `two_fa_secret` encrypted with AES-256-GCM before DB write |

### CSRF Protection

Every session issues a CSRF token stored in the session. The `CsrfMiddleware` enforces this on all `POST`, `PUT`, `PATCH`, `DELETE` requests:

1. Web forms: token in hidden field `<input name="_csrf_token">`.
2. AJAX: token read from `<meta name="csrf-token">`, sent as `X-CSRF-Token` header.
3. Payment webhooks: exempt (use gateway signature verification instead).

### SQL Injection Prevention

All database access uses PDO with named parameters exclusively:
```php
// CORRECT
$stmt = $pdo->prepare('SELECT * FROM users WHERE email = :email');
$stmt->execute([':email' => $email]);

// FORBIDDEN — never interpolated
// $pdo->query("SELECT * FROM users WHERE email = '$email'");
```

Code review gates enforce this via a custom PHPStan rule that fails CI if any raw string interpolation into PDO query methods is detected.

### XSS Prevention

All user-supplied content rendered in HTML is escaped through a helper:
```php
function e(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
```

Rich-text lesson bodies are sanitised using an HTML allowlist (HTMLPurifier) before storage and again before rendering.

### Rate Limiting

Nginx-level: `limit_req_zone $binary_remote_addr zone=api:10m rate=100r/m`
Application-level backup via `RateLimitMiddleware` using Redis `INCR` + `EXPIRE`:
```php
$key = "ratelimit:{$ip}:" . floor(time() / 60);
$count = $redis->incr($key);
$redis->expire($key, 60);
if ($count > 100) { return response(429); }
```

### TLS & Transport Security

- Nginx terminates TLS 1.2/1.3 with HSTS headers (`max-age=31536000; includeSubDomains`).
- OCSP stapling enabled.
- Weak cipher suites disabled (`ssl_ciphers ECDHE-ECDSA-AES128-GCM-SHA256:...`).

### POPIA Compliance

| POPIA Requirement | Implementation |
|---|---|
| Lawful basis | Explicit consent checkbox at registration |
| Data access request | Self-service export endpoint (`GET /api/v1/me/export`) |
| Data deletion | Soft-delete then hard-delete after 30-day window (`deleted_at`) |
| Breach notification | Automated alert to Super_Admin within 15 min; 72-hr notification SLA tracked |
| Data minimisation | No collection of data not required for service delivery |
| Retention | Analytics retained 3 years; personal data reviewable after account deletion |


---

## AI Integration Design (Mzamo AI)

### Architecture

The AI layer is fully decoupled from the core application through an `AIServiceInterface`. The concrete implementation (`OpenAIService`) calls an OpenAI-compatible HTTP API. Swapping providers (e.g., to Google Gemini or a local model) requires only a new implementation class and a config change.

```
Student → AIController
         → AIService
              → RateLimiter (10/day for Free tier; Redis counter)
              → SubscriptionGuard (blocks Free tier)
              → OpenAIService.ask(prompt)
                    → HTTP POST to AI provider
                    → returns AIResponse DTO
              → ai_interactions table (persisted)
              → AIResponse returned to student
```

### Prompt Engineering

Each request to the AI model prepends a system prompt that constrains the AI to CAPS-relevant content:

```
System: You are Mzamo, an academic tutor for South African Grade 12 students 
following the CAPS curriculum. You ONLY answer questions related to CAPS 
subjects and academic learning. If a question is unrelated to academics, 
politely redirect the student to their subjects. Always respond in the 
student's preferred language ({lang}). Keep answers concise and 
curriculum-aligned.

Subject context: {subject_name}
Student grade: 12
```

If the AI's response does not relate to CAPS content (detected via a keyword classifier layer), the response is replaced with a standard redirect message.

### Conversation Context

The conversation history for a session is maintained as a Redis list (`ai_session:{userId}:{date}`) with a 24-hour TTL. On each new question, the last 6 messages (3 exchanges) are prepended to maintain coherent context without exceeding token limits.

### Moderation Flow

```
Student rates response 1-2 stars
    → interaction.flagged = true
    → notification sent to Super_Admin (in-platform + email)
    → student offered "Escalate to Tutor" button
         → creates a message thread with assigned Subject tutor
```


---

## Payment Integration

### Supported Gateways

| Gateway | Use case | Method |
|---|---|---|
| PayFast | Individual Premium subscriptions; most popular SA gateway | Redirect + ITN webhook |
| Peach Payments | School licence invoicing; card payments | Redirect + webhook |

### Payment Flow

```
1. User selects plan (Premium monthly/annual or School licence)
2. POST /api/v1/payments/initiate
   → PaymentService creates pending payment row (status='pending')
   → Builds gateway-specific signed redirect URL
   → Returns { payment_url, payment_id } to client
3. Browser redirects to gateway checkout page
4. User pays
5. Gateway POSTs ITN/webhook to /api/v1/payments/webhook/{gateway}
   → PaymentService.handleWebhook()
        → Verifies gateway signature (HMAC / RSA)
        → Matches payment by gateway_reference
        → Updates payment.status = 'completed'
        → Upgrades student.subscription_tier
        → Generates PDF invoice (Dompdf)
        → Sends confirmation email
6. Gateway redirects browser back to Platform
   → Platform displays success/failure based on payment.status
```

### PayFast Specifics

- ITN signature: MD5 hash of sorted query string with passphrase appended.
- Verification: additional server-to-server call to `https://sandbox.payfast.co.za/eng/query/validate` (sandbox) / `https://www.payfast.co.za/eng/query/validate` (production).
- Recurring billing: PayFast subscription token stored (tokenised, not raw card data) in `payments` table `gateway_reference`.

### Peach Payments Specifics

- Webhook signature: SHA-256 HMAC with gateway-provided secret.
- 3D Secure 2.0 supported.

### Failure and Grace Period

```
Recurring payment fails
  → Immediate: email to subscriber ("Payment failed, please update card")
  → Day 1-7:   grace period active; Premium access maintained
  → Day 8:     subscription_tier downgraded to 'free'
  → audit_log: event='subscription_downgrade', detail={reason:'payment_failure'}
```

### Invoice Generation

Invoices are generated using Dompdf from a blade-style PHP template:
- VAT-compliant (15% VAT line item)
- Takalani Technologies VAT number
- Payment reference, amount in ZAR, student details
- Stored at `storage/invoices/{userId}/{paymentId}.pdf`
- Accessible only to the owning user and Super_Admin


---

## Gamification Engine Design

### XP Award Pipeline

```
Learning event occurs (lesson complete, quiz pass, etc.)
    → GamificationService.awardXp(studentId, eventType, xp)
        → INSERT into xp_events
        → UPDATE students SET total_xp = total_xp + xp
        → Redis: INCRBY xp:{studentId} {xp}
        → dispatch BadgeCheckJob (async queue)
        → dispatch LeaderboardUpdateJob (async queue)
```

All XP mutations are wrapped in a MySQL transaction to prevent partial updates.

### Badge Award Logic

```php
// BadgeCheckJob runs after every XP event
foreach ($badgeCatalogue as $badge) {
    if (!studentHasBadge($studentId, $badge->id) && criteriaFulfilled($studentId, $badge)) {
        awardBadge($studentId, $badge);
        dispatchNotification($studentId, 'badge_awarded', ['badge' => $badge]);
    }
}
```

Badge criteria are stored as JSON in `badges.criteria`:
```json
{ "event": "quiz_pass", "count": 10 }
{ "event": "lesson_complete", "all_in_subject": true }
{ "event": "daily_streak", "days": 7 }
```

### Leaderboard Update Strategy

Leaderboards are not computed on every request. Instead:
- A Redis sorted set (`leaderboard:national`, `leaderboard:school:{id}`, `leaderboard:class:{id}`) is updated by `LeaderboardUpdateJob` using `ZADD`.
- The view layer reads from Redis (`ZREVRANGE ... WITHSCORES`), making leaderboard reads O(log N).
- A MySQL `leaderboard_snapshots` row is written every 5 minutes for persistence and analytics.

### XP Configuration

XP values are configurable per lesson and per quiz (stored in `lessons.xp_value`, `quizzes.xp_value`). Fixed events:

| Event | XP |
|---|---|
| Lesson complete | Configurable (default 10) |
| Quiz pass | Configurable (default 20) |
| Exam complete | 50 (fixed) |
| Helpful forum answer | 5 (fixed) |
| Daily login streak | 5/day |

### Certificate Generation

When `students.total_xp` crosses a configurable threshold (stored in `app.php`):
```
GamificationService.generateCertificate(studentId, threshold)
    → check no existing certificate for this threshold
    → generate PDF via Dompdf (certificate template)
    → store at storage/certificates/{studentId}/{uuid}.pdf
    → INSERT into certificates
    → notify student (in-platform + email)
```


---

## File Storage Architecture

### Storage Layout

```
storage/
├── uploads/
│   ├── resources/{subjectCode}/{tutorId}/{uuid}.{ext}
│   ├── avatars/{userId}/{uuid}.jpg
│   ├── lesson-images/{lessonId}/{uuid}.{ext}
│   └── exam-attachments/{examId}/{uuid}.pdf
├── generated/
│   ├── invoices/{userId}/{paymentId}.pdf
│   └── certificates/{studentId}/{uuid}.pdf
└── logs/
    ├── app.log
    ├── error.log
    └── audit.log
```

### File Upload Rules

| File type | Max size | Validation |
|---|---|---|
| PDF | 50 MB | MIME type `application/pdf`, extension `.pdf` |
| MP4 | 500 MB | MIME type `video/mp4` |
| MP3 | 50 MB | MIME type `audio/mpeg` |
| PNG/JPG | 10 MB | MIME type check + GD dimension validation |
| SVG | 1 MB | XML sanitisation to remove embedded JS |

### Virus Scanning

All uploaded files pass through ClamAV before being made available:
```php
// StorageService.virusScan($tmpPath): bool
$result = shell_exec("clamdscan --no-summary {$tmpPath}");
if (str_contains($result, 'FOUND')) {
    unlink($tmpPath);
    throw new VirusScanException('File rejected: malware detected');
}
```

ClamAV runs as a sidecar Docker service (`clamav`). Updates daily via `freshclam`.

### Nginx Protection

Uploaded files are served through PHP (not directly by Nginx) so that RBAC and subscription checks are enforced:
```nginx
location /uploads/ {
    deny all;   # Block direct access
}
```

Access is via a download controller:
```
GET /api/v1/resources/{id}/download
    → RBACMiddleware (auth + subscription tier check)
    → readfile($filePath) with correct Content-Type header
```


---

## Caching Strategy (Redis)

### Cache Key Taxonomy

```
sess:{sessionId}                     → PHP session data (TTL 3600s)
ratelimit:{ip}:{minuteBucket}        → request count (TTL 60s)
rbac:permissions                     → serialised role→permission map (TTL 600s)
cache:subject:{id}                   → subject detail (TTL 300s)
cache:lessons:subject:{id}:page:{n}  → paginated lesson list (TTL 300s)
cache:quiz:{id}                      → quiz + questions (TTL 300s)
cache:leaderboard:national           → Redis sorted set (permanent, updated on XP event)
cache:leaderboard:school:{id}        → Redis sorted set
cache:leaderboard:class:{id}         → Redis sorted set
xp:{studentId}                       → current XP count (TTL until next midnight)
ai_session:{userId}:{date}           → AI conversation history (TTL 86400s)
ai_daily:{studentId}:{date}          → AI request count for free-tier limit (TTL 86400s)
```

### Cache Invalidation Rules

| Event | Keys Invalidated |
|---|---|
| Lesson published/updated | `cache:lessons:subject:{id}:page:*` |
| Quiz updated | `cache:quiz:{id}` |
| Subject added/modified | `cache:subject:{id}` |
| Role permission change | `rbac:permissions` |
| XP awarded | Leaderboard sorted sets updated (not invalidated) |
| User session invalidated | `sess:{sessionId}` deleted |

### Cache Miss Handling

The `CacheService` wrapper uses a cache-aside pattern:
```php
public function remember(string $key, int $ttl, callable $loader): mixed {
    $cached = $this->redis->get($key);
    if ($cached !== false) {
        return unserialize($cached);
    }
    $value = $loader();
    $this->redis->setex($key, $ttl, serialize($value));
    return $value;
}
```

### Session Storage

PHP sessions use a custom `RedisSessionHandler`:
- Session ID is a cryptographically random 32-byte token (`bin2hex(random_bytes(32))`).
- Session is stored as JSON, not PHP's native serialize format, for portability.
- Absolute TTL: 60 minutes (requirement 1.11).
- On role change, all sessions for the user are deleted via a `SCAN`-based search on `sess:*` + user_id lookup.


---

## Correctness Properties

*A property is a characteristic or behavior that should hold true across all valid executions of a system — essentially, a formal statement about what the system should do. Properties serve as the bridge between human-readable specifications and machine-verifiable correctness guarantees.*

### Property 1: Password Validation Is a Decision Function

*For any* arbitrary string submitted as a registration password, the validation result must be `true` if and only if the string is at least 8 characters long, contains at least one uppercase letter, at least one digit, and at least one special character — and `false` for all other strings.

**Validates: Requirements 1.2**

---

### Property 2: Password Storage Round-Trip

*For any* valid password string, hashing it with bcrypt and then verifying the original password against the hash must always return `true`. The stored hash must never equal the plaintext password.

**Validates: Requirements 1.4**

---

### Property 3: Account Lockout Threshold

*For any* sequence of N consecutive failed login attempts for a given account within 15 minutes, the account must be locked if and only if N is greater than or equal to 5. After 30 minutes, the account must be unlocked regardless of prior attempts.

**Validates: Requirements 1.8**

---

### Property 4: RBAC Access Is Permission-Exact

*For any* (role, route) pair, access must be granted if and only if the role's permission set contains the permission code mapped to that route. No role must ever receive access to a route for which it holds no permission entry.

**Validates: Requirements 2.1, 2.2**

---

### Property 5: Role Hierarchy Inheritance

*For any* permission P and any two roles R_low and R_high where R_high is above R_low in the hierarchy, if R_low has permission P then R_high must also have permission P.

**Validates: Requirements 2.3**

---

### Property 6: Quiz Score Formula

*For any* quiz attempt with `total` questions where `correct` answers are marked correct, the calculated score must equal `(correct / total) * 100`, clamped between 0 and 100. The score must never exceed 100 or be negative.

**Validates: Requirements 5.2**

---

### Property 7: Quiz Attempt Limit Enforcement

*For any* quiz with a configured maximum attempt count M, a student who has already completed M attempts must be unable to start a new attempt. A student with fewer than M attempts must be allowed to start.

**Validates: Requirements 5.5**

---

### Property 8: Question Shuffle Is a Permutation

*For any* list of questions in a quiz, the shuffled question list returned to the student must contain exactly the same set of questions (no additions, no removals) — only the order may differ.

**Validates: Requirements 5.7**

---

### Property 9: Exam Report Completeness

*For any* submitted exam with N sections, the generated performance report must contain exactly N section scores, a total score, and a time-spent value per section. No section may be absent from the report.

**Validates: Requirements 6.7**

---

### Property 10: XP Award Invariant

*For any* XP-earning event with a configured `xp_value`, the student's `total_xp` after the event must equal the student's `total_xp` before the event plus `xp_value`. Total XP must never decrease as a result of an XP-awarding operation.

**Validates: Requirements 11.1**

---

### Property 11: Leaderboard Ordering Invariant

*For any* set of students with distinct XP totals in the same leaderboard scope, the rank positions returned must be in strictly descending order of XP — a student with higher XP must always have a lower (better) rank number than a student with lower XP.

**Validates: Requirements 11.4**

---

### Property 12: Subscription Tier Reflects Payment Outcome

*For any* payment record with `status = 'completed'`, the associated user's `subscription_tier` must equal the `tier` recorded in that payment. A user with no completed payment record must remain on the Free tier.

**Validates: Requirements 12.3**

---

### Property 13: CSRF Token Validation Is Exact

*For any* state-changing HTTP request, the request must be accepted if and only if the submitted CSRF token is identical to the token stored in the current session. Requests with missing, empty, or mismatched tokens must always be rejected.

**Validates: Requirements 14.3**

---

### Property 14: Low-Performance Alert Threshold

*For any* student enrolled in one or more subjects, an alert must be triggered if and only if the student's average score in at least one enrolled subject falls below 40%. Students whose minimum subject average is exactly 40% or above must not trigger an alert.

**Validates: Requirements 9.6**

---

### Property 15: Language Preference Round-Trip

*For any* valid language code supported by the platform, setting a user's preferred language and then retrieving the user's profile must return that same language code. The preference must persist across sessions.

**Validates: Requirements 16.2**


---

## Error Handling

### Error Response Standards

All errors follow the envelope format. HTTP status codes map to error categories:

| Status | Meaning | Example |
|---|---|---|
| 400 | Validation error | Missing required field, invalid format |
| 401 | Unauthenticated | No session / expired session |
| 403 | Forbidden | Role lacks permission |
| 404 | Not found | Resource or record does not exist |
| 409 | Conflict | Email already registered |
| 422 | Unprocessable | Business rule violation (e.g. max attempts reached) |
| 429 | Rate limited | Over 100 requests/min |
| 500 | Internal error | Uncaught exception (details hidden from client) |

### Exception Hierarchy

```php
AppException (base)
├── ValidationException     → 400
├── AuthenticationException → 401
├── AuthorisationException  → 403
├── NotFoundException       → 404
├── ConflictException       → 409
├── BusinessRuleException   → 422
└── ExternalServiceException → 503 (AI provider, payment gateway down)
```

### Error Logging

- All `WARNING` and above PHP errors are captured by a custom error handler and written to `storage/logs/error.log` in structured JSON format.
- `ExternalServiceException` triggers an additional alert to Super_Admin if the service is unavailable for more than 60 seconds (checked via Redis `INCR` counter).
- Stack traces are never exposed in API responses; error IDs are included so Super_Admin can correlate logs.

### Database Failure Handling

- All Service methods that write to the database wrap operations in `try/catch (PDOException)`.
- Connection failures are retried once after 500ms; on second failure a `503` is returned.
- XP mutations use `BEGIN TRANSACTION` / `COMMIT` / `ROLLBACK` to ensure atomicity.


---

## Testing Strategy

### Framework and Libraries

| Tool | Purpose |
|---|---|
| PHPUnit 11 | Unit and integration tests |
| Eris (PHP PBT library) | Property-based testing (Composer: `eris/eris`) |
| Mockery | Mock generation for service dependencies |
| Pest PHP | Alternative test runner with cleaner syntax (optional) |
| SQLite (in-memory) | Fast DB layer for unit tests |
| Testcontainers PHP | Full MySQL + Redis containers for integration tests |

### Dual Testing Approach

**Unit tests** cover specific examples, edge cases, and error conditions:
- `AuthService::validatePassword()` with known valid/invalid examples
- `QuizService::calculateScore()` with boundary values (0/0, 1/1, 0/5)
- `GamificationService::awardXp()` transaction rollback on DB failure
- `PaymentService::handleWebhook()` with known PayFast ITN payloads

**Property tests** verify universal properties across all inputs (see Correctness Properties section). Each property test is tagged with a comment referencing the design document property.

### Property Test Configuration

- Minimum **100 iterations** per property test.
- Each test comment format: `// Feature: mzamo-education-platform, Property {N}: {property_title}`
- Property tests for pure logic (password validation, score calculation) run in CI on every commit.
- Property tests touching the database use an in-memory SQLite instance.

### Property Test Examples (PHPUnit + Eris)

```php
// Feature: mzamo-education-platform, Property 1: Password Validation Is a Decision Function
public function testPasswordValidationIsDecisionFunction(): void
{
    $this->forAll(
        Generator\string()
    )->then(function (string $password) {
        $isValid = PasswordValidator::validate($password);
        $meetsRules = strlen($password) >= 8
            && preg_match('/[A-Z]/', $password)
            && preg_match('/[0-9]/', $password)
            && preg_match('/[^a-zA-Z0-9]/', $password);
        $this->assertEquals($meetsRules, $isValid);
    });
}

// Feature: mzamo-education-platform, Property 6: Quiz Score Formula
public function testQuizScoreFormula(): void
{
    $this->forAll(
        Generator\choose(1, 50),          // total questions
        Generator\choose(0, 50)           // correct answers
    )->when(fn($total, $correct) => $correct <= $total)
     ->then(function (int $total, int $correct) {
        $score = QuizService::calculateScore($correct, $total);
        $expected = ($correct / $total) * 100;
        $this->assertEqualsWithDelta($expected, $score, 0.001);
        $this->assertGreaterThanOrEqual(0, $score);
        $this->assertLessThanOrEqual(100, $score);
    });
}

// Feature: mzamo-education-platform, Property 8: Question Shuffle Is a Permutation
public function testQuestionShuffleIsPermutation(): void
{
    $this->forAll(
        Generator\seq(Generator\nat())
    )->then(function (array $questionIds) {
        $shuffled = QuizService::shuffleQuestions($questionIds);
        $this->assertCount(count($questionIds), $shuffled);
        $this->assertEquals(sort($questionIds), sort($shuffled));
    });
}
```

### Integration Test Coverage

| Area | Strategy |
|---|---|
| Payment webhook | Mock gateway response → verify tier upgrade |
| AI service timeout | Mock HTTP client → verify graceful 503 fallback |
| Email notifications | Mailpit SMTP → verify delivery and content |
| File upload + virus scan | Mock ClamAV → verify accept/reject |
| Redis session invalidation | Real Redis → verify TTL and role-change eviction |
| Leaderboard sorted sets | Real Redis → verify ZADD + ZREVRANGE ordering |

### Smoke Tests

- Platform health check returns 200 with DB + Redis connectivity: `GET /api/v1/health`
- Redis session TTL is set to 3600 seconds
- ClamAV daemon is reachable and returns version string
- PayFast and Peach Payments sandbox endpoints are reachable

### CI/CD Pipeline

```
Commit → GitHub Actions
  1. composer install
  2. php-cs-fixer (style)
  3. phpstan --level=8 (static analysis, including raw-SQL injection check)
  4. phpunit --testsuite unit (SQLite in-memory)
  5. phpunit --testsuite property (Eris, 100 iterations)
  6. docker-compose up -d → phpunit --testsuite integration
  7. docker-compose down
```

All stages must pass before merge to `main`.

