# Implementation Plan: Mzamo Education Platform

## Overview

Implement the Mzamo Grade 12 CAPS online learning platform as a PHP 8.2+ MVC web application. The build is structured in layers: infrastructure and project scaffold first, then authentication and RBAC, followed by each feature domain (lessons, quizzes, exams, gamification, AI, resources, payments, communication, analytics), with security hardening and API surface wired together throughout.

## Tasks

- [-] 1. Scaffold project structure and Docker environment
  - Create the full MVC directory layout (`app/Controllers`, `app/Models`, `app/Services`, `app/Middleware`, `app/Helpers`, `app/Views`, `routes/`, `config/`, `public/`, `storage/`, `migrations/`, `tests/`)
  - Write `docker-compose.yml` with services: `nginx`, `php` (8.2-FPM), `mysql` (8.0), `redis` (7), `mailpit`, `clamav`
  - Write `docker/nginx/default.conf` with FastCGI pass to PHP-FPM, TLS stub, and `location /uploads/ { deny all; }`
  - Write `public/index.php` front controller that bootstraps the DI container and env config
  - Create `bootstrap/app.php` wiring the DI container, env loader, and error handler
  - Set up `composer.json` with PHPUnit 11, Eris (eris/eris), Mockery, Dompdf, HTMLPurifier
  - _Requirements: 15.1, 15.3_

- [-] 2. Database migrations and core schema
  - Write migration files for all core tables in order of FK dependencies: `users`, `schools`, `students`, `tutors`, `parents`, `parent_students`, `subjects`, `student_subjects`, `tutor_subjects`, `roles`, `permissions`, `role_permissions`
  - Write migration files for content tables: `lessons`, `lesson_drafts`, `lesson_progress`, `quizzes`, `questions`, `question_options`, `quiz_attempts`, `attempt_answers`, `exams`, `exam_questions`, `exam_submissions`, `exam_answers`, `resources`
  - Write migration files for gamification, communication, payment, and audit tables: `xp_events`, `badges`, `badge_awards`, `certificates`, `leaderboard_snapshots`, `payments`, `messages`, `forum_posts`, `forum_replies`, `notifications`, `audit_logs`, `ai_interactions`
  - Write a migration runner script (`bin/migrate.php`) that applies pending migrations in order
  - Seed `roles` and `permissions` tables with all defined role/permission codes and seed `role_permissions` with the full RBAC map from `config/rbac.php`
  - _Requirements: 2.5, 13.1, 15.1, 15.6_

- [ ] 3. Core infrastructure services
  - [ ] 3.1 Implement `CacheService` with `remember()` cache-aside pattern using Redis `SETEX`/`GET` (serialize/unserialize)
    - Implement cache invalidation helpers for each invalidation rule defined in the design
    - _Requirements: 15.4_
  - [-] 3.2 Implement `RedisSessionHandler` storing sessions as JSON with 60-minute absolute TTL
    - Session ID must be `bin2hex(random_bytes(32))`; `session_regenerate_id(true)` called on login
    - _Requirements: 1.7, 1.11_
  - [-] 3.3 Implement `Router` that maps URI + HTTP method to Controller/action and resolves route → permission code for RBAC
    - Register all routes from `routes/web.php` and `routes/api.php`
    - _Requirements: 15.2_
  - [~] 3.4 Implement middleware stack: `RateLimitMiddleware`, `SessionMiddleware`, `AuthMiddleware`, `RBACMiddleware`, `CsrfMiddleware`, `TwoFactorMiddleware`, `SubscriptionMiddleware`
    - `RateLimitMiddleware`: Redis INCR sliding-window, return 429 on breach
    - `RBACMiddleware`: load permissions from Redis cache (`rbac:permissions`, TTL 600s); return 403 + audit log on mismatch
    - `CsrfMiddleware`: validate `_csrf_token` / `X-CSRF-Token` on POST/PUT/PATCH/DELETE; exempt payment webhook routes
    - _Requirements: 2.1, 2.2, 14.3, 14.6_
  - [~] 3.5 Write property test for CSRF token validation
    - **Property 13: CSRF Token Validation Is Exact**
    - **Validates: Requirements 14.3**
  - [~] 3.6 Implement `AuditService` that writes to `audit_logs` with user ID, event, IP, user agent, detail JSON
    - Must be callable from any service/middleware asynchronously via Redis queue
    - _Requirements: 1.12, 14.7_
  - [~] 3.7 Implement `e()` XSS-escape helper and integrate HTMLPurifier for rich-text content sanitisation
    - _Requirements: 14.5_
  - [~] 3.8 Implement API response envelope helper returning `{success, data, meta, message, errors}` JSON structure
    - Implement `AppException` hierarchy mapping to HTTP status codes
    - _Requirements: 15.2_

- [ ] 4. Authentication system
  - [~] 4.1 Implement `PasswordValidator::validate()` — checks min 8 chars, uppercase, digit, special character
    - _Requirements: 1.2_
  - [~] 4.2 Write property test for password validation
    - **Property 1: Password Validation Is a Decision Function**
    - **Validates: Requirements 1.2**
  - [~] 4.3 Implement `AuthService::register()` — validates uniqueness, formats email, bcrypt cost 12, student province/school/parent prompts, tutor pending status
    - Return 409 `ConflictException` if email exists without revealing account status
    - _Requirements: 1.1, 1.2, 1.3, 1.4, 1.5, 1.6_
  - [~] 4.4 Write property test for password storage round-trip
    - **Property 2: Password Storage Round-Trip**
    - **Validates: Requirements 1.4**
  - [~] 4.5 Implement `AuthService::login()` — credential check, brute-force lockout (5 attempts / 15 min → 30 min lock), session creation, audit log write
    - _Requirements: 1.7, 1.8, 1.12_
  - [~] 4.6 Write property test for account lockout threshold
    - **Property 3: Account Lockout Threshold**
    - **Validates: Requirements 1.8**
  - [~] 4.7 Implement `AuthService::verifyOtp()` — TOTP OTP email delivery, 5-minute validity, `TwoFactorMiddleware` enforcement
    - _Requirements: 1.9_
  - [~] 4.8 Implement `AuthService::resetPassword()` — single-use SHA-256 token, stored hashed, 30-minute TTL
    - _Requirements: 1.10_
  - [~] 4.9 Implement `AuthService::logout()` — invalidate Redis session key
    - _Requirements: 1.11_
  - [~] 4.10 Implement `AuthController` with routes: `POST /api/v1/auth/register`, `POST /api/v1/auth/login`, `POST /api/v1/auth/verify-otp`, `POST /api/v1/auth/logout`, `POST /api/v1/auth/forgot-password`, `POST /api/v1/auth/reset-password`, `GET /api/v1/auth/me`
    - _Requirements: 1.1–1.12_
  - [~] 4.11 Write unit tests for `AuthService` edge cases
    - Test duplicate email registration, invalid password formats, lockout boundary (4 vs 5 attempts), expired OTP, expired reset token
    - _Requirements: 1.2, 1.3, 1.8, 1.9, 1.10_

- [~] 5. Checkpoint — Ensure authentication tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [ ] 6. RBAC system
  - [~] 6.1 Implement `RBACService` — load `role_permissions` from MySQL into Redis (`rbac:permissions`, TTL 600s), provide `hasPermission(role, permissionCode): bool` method
    - Implement role hierarchy inheritance logic (super_admin inherits all; school_admin scoped to own school)
    - _Requirements: 2.1, 2.3, 2.4, 2.5_
  - [~] 6.2 Write property test for RBAC access exactness
    - **Property 4: RBAC Access Is Permission-Exact**
    - **Validates: Requirements 2.1, 2.2**
  - [~] 6.3 Write property test for role hierarchy inheritance
    - **Property 5: Role Hierarchy Inheritance**
    - **Validates: Requirements 2.3**
  - [~] 6.4 Implement Super_Admin role-change endpoint `POST /api/v1/admin/users/{id}/role` — updates DB, invalidates all sessions for affected user within 60 seconds via Redis SCAN
    - Write to audit log on every role change
    - _Requirements: 2.5, 2.6_
  - [~] 6.5 Write unit tests for RBAC edge cases
    - Test 403 response on permission mismatch, audit log written, school-scoped write restriction
    - _Requirements: 2.2, 2.4_

- [ ] 7. Subject and CAPS content catalogue
  - [~] 7.1 Implement `Subject` model and `SubjectService` with CRUD; seed all 30+ CAPS subjects with codes, names, and group names per Requirement 13.1
    - `GET /api/v1/subjects` (paginated, filterable by group and language)
    - _Requirements: 13.1, 13.2_
  - [~] 7.2 Implement student subject enrolment — `POST /api/v1/students/{id}/subjects` writing to `student_subjects`; enforce Free-tier limit of 3 subjects via `SubscriptionMiddleware`
    - _Requirements: 3.2, 3.8_
  - [~] 7.3 Write unit tests for subject enrolment
    - Test Free-tier 3-subject cap, duplicate enrolment prevention, subscription check
    - _Requirements: 3.2, 3.8_

- [ ] 8. Lesson system
  - [~] 8.1 Implement `Lesson` model and `LessonService::create/update/publish()` with rich-text body (HTMLPurifier sanitisation), CAPS topic tagging, difficulty, and `xp_value`
    - Enforce publish validation: must be linked to a subject, have a title, contain ≥200 words
    - _Requirements: 4.2, 4.3, 4.6_
  - [~] 8.2 Implement auto-save draft mechanism — `lesson_drafts` table, auto-persist every 60s via client-side PATCH + server upsert; expose last-10-versions restore endpoint
    - _Requirements: 4.7_
  - [~] 8.3 Implement `LessonController` with routes: `GET /api/v1/lessons` (paginated, full-text search), `GET /api/v1/lessons/{id}`, `POST /api/v1/lessons`, `PUT /api/v1/lessons/{id}`
    - Cache `cache:lessons:subject:{id}:page:{n}` (TTL 300s); invalidate on publish/update
    - _Requirements: 3.6, 4.1, 15.2, 15.6_
  - [~] 8.4 Implement lesson progress tracking — `POST /api/v1/lessons/{id}/progress` writing to `lesson_progress`; mark complete when `progress_pct = 100`; award XP via `GamificationService::awardXp()` on completion
    - _Requirements: 3.3, 3.4_
  - [~] 8.5 Implement tutor lesson analytics — `GET /api/v1/lessons/{id}/analytics` returning total views, average time on page, quiz completion rate, average quiz score
    - _Requirements: 4.8_
  - [~] 8.6 Write unit tests for lesson publishing
    - Test word-count validation, subject-link requirement, draft restore, XP award on completion
    - _Requirements: 4.3, 4.7, 3.4_

- [ ] 9. Quiz system
  - [~] 9.1 Implement `QuizService::calculateScore()` — `(correct / total) * 100`, clamped 0–100
    - _Requirements: 5.2_
  - [~] 9.2 Write property test for quiz score formula
    - **Property 6: Quiz Score Formula**
    - **Validates: Requirements 5.2**
  - [~] 9.3 Implement `QuizService::startAttempt()` — check attempt count ≤ max_attempts, create `quiz_attempts` row, apply question/option shuffle if enabled
    - _Requirements: 5.1, 5.5, 5.7_
  - [~] 9.4 Write property test for quiz attempt limit enforcement
    - **Property 7: Quiz Attempt Limit Enforcement**
    - **Validates: Requirements 5.5**
  - [~] 9.5 Write property test for question shuffle is a permutation
    - **Property 8: Question Shuffle Is a Permutation**
    - **Validates: Requirements 5.7**
  - [~] 9.6 Implement `QuizService::submitAnswer()` and `QuizService::submitQuiz()` — record answers, grade MCQ/true-false/fill-blank automatically, persist score, award XP on pass
    - Auto-submit on timer expiry (timer handled client-side, forced submit on POST)
    - _Requirements: 5.1, 5.2, 5.4, 5.6_
  - [~] 9.7 Implement quiz result view — answer explanations, correct vs student answer distinction, pass/fail with revision lesson recommendations
    - _Requirements: 5.3, 5.8_
  - [~] 9.8 Implement `QuizController` with routes: `GET /api/v1/quizzes/{id}`, `POST /api/v1/quizzes/{id}/attempt`, `PUT /api/v1/quizzes/attempts/{attemptId}/answer`, `POST /api/v1/quizzes/attempts/{attemptId}/submit`, `GET /api/v1/quizzes/attempts/{attemptId}/result`
    - Cache quiz metadata (`cache:quiz:{id}`, TTL 300s); invalidate on update
    - _Requirements: 5.1–5.8_
  - [~] 9.9 Write unit tests for quiz system edge cases
    - Test max-attempts block, timer-zero auto-submit, shuffle disabled flag, score boundary values
    - _Requirements: 5.5, 5.6, 5.7_

- [~] 10. Checkpoint — Ensure quiz and lesson tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [ ] 11. Exam system
  - [~] 11.1 Implement `Exam`, `ExamQuestion`, `ExamSubmission`, and `ExamAnswer` models; implement `ExamService::startExam()` — create submission row, log tab-switch events in `audit_logs`
    - Enforce Free-tier limit of 2 exam attempts per subject per month
    - _Requirements: 6.1, 6.2, 6.8_
  - [~] 11.2 Implement `ExamService::submitExam()` — auto-grade MCQ/fill-blank questions, set manual-grading-required questions to ungraded, auto-submit when timer reaches zero
    - Assign manual-grading submissions to available tutor within 48 hours
    - _Requirements: 6.3, 6.4, 6.5_
  - [~] 11.3 Implement `ExamService::gradeManualQuestions()` and tutor marking workflow — `PUT /api/v1/exams/submissions/{id}/grade`; notify student via `NotificationService` on mark submission
    - _Requirements: 6.5, 6.6_
  - [~] 11.4 Implement exam performance report generation — per-submission report with total score, score per section, time per section, class average comparison
    - _Requirements: 6.7_
  - [~] 11.5 Write property test for exam report completeness
    - **Property 9: Exam Report Completeness**
    - **Validates: Requirements 6.7**
  - [~] 11.6 Implement `ExamController` with routes: `POST /api/v1/exams/{id}/start`, `PUT /api/v1/exams/submissions/{id}/answer`, `POST /api/v1/exams/submissions/{id}/submit`, `PUT /api/v1/exams/submissions/{id}/grade`
    - _Requirements: 6.1–6.8_
  - [~] 11.7 Write unit tests for exam system edge cases
    - Test tab-switch audit log, auto-submit on timer, Free-tier attempt cap, 48-hour assignment deadline
    - _Requirements: 6.2, 6.3, 6.5, 6.8_

- [ ] 12. Gamification engine
  - [~] 12.1 Implement `GamificationService::awardXp()` — transactional INSERT to `xp_events` + UPDATE `students.total_xp` + Redis `INCRBY xp:{studentId}`; dispatch `BadgeCheckJob` and `LeaderboardUpdateJob` via Redis queue
    - _Requirements: 11.1_
  - [~] 12.2 Write property test for XP award invariant
    - **Property 10: XP Award Invariant**
    - **Validates: Requirements 11.1**
  - [~] 12.3 Implement `BadgeCheckJob` — iterate badge catalogue, check JSON criteria (`quiz_pass count`, `lesson_complete all_in_subject`, `daily_streak days`), award badge and dispatch notification
    - Seed badge catalogue: First Lesson, 7-Day Streak, Quiz Master, Subject Champion, Top 10 Leaderboard, Full House
    - _Requirements: 11.2, 11.3_
  - [~] 12.4 Implement leaderboard Redis sorted sets (`leaderboard:national`, `leaderboard:school:{id}`, `leaderboard:class:{id}`) updated by `LeaderboardUpdateJob` via `ZADD`; write `leaderboard_snapshots` row every 5 minutes
    - _Requirements: 11.4_
  - [~] 12.5 Write property test for leaderboard ordering invariant
    - **Property 11: Leaderboard Ordering Invariant**
    - **Validates: Requirements 11.4**
  - [~] 12.6 Implement `GamificationService::generateCertificate()` — check XP threshold crossing, generate PDF via Dompdf, INSERT to `certificates`, notify student
    - Implement XP history timeline endpoint `GET /api/v1/students/{id}/xp-history`
    - _Requirements: 11.5, 11.6_
  - [~] 12.7 Implement daily login streak tracking — on each login check `students.last_activity_date`; increment `streak_days` and award 5 XP if last activity was yesterday
    - _Requirements: 11.1_
  - [~] 12.8 Write unit tests for gamification edge cases
    - Test XP transaction rollback on DB failure, duplicate badge prevention, certificate threshold idempotency
    - _Requirements: 11.1, 11.2, 11.5_

- [~] 13. Checkpoint — Ensure gamification tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [ ] 14. Resource library
  - [~] 14.1 Implement `StorageService::upload()` — MIME type + extension validation, file-size enforcement, SVG XML sanitisation, ClamAV virus scan via `clamdscan`; reject on scan failure
    - File types: PDF (50 MB), MP4 (500 MB), MP3 (50 MB), PNG/JPG (10 MB), SVG (1 MB)
    - _Requirements: 4.5, 8.4_
  - [~] 14.2 Implement `Resource` model and `ResourceService` — store path, type, size, topic, difficulty, tier_access; track view/download counts; support versioning (parent_id, is_current flag)
    - _Requirements: 8.1, 8.5, 8.7_
  - [~] 14.3 Implement `ResourceController` with routes: `GET /api/v1/resources` (full-text search, filters by subject/type/tier/date, results ≤2s), `POST /api/v1/resources`, `GET /api/v1/resources/{id}/download`
    - Download route enforces RBAC + subscription tier; serves file via `readfile()` (never direct Nginx)
    - Restrict Free-tier users from Premium resources with upgrade prompt
    - _Requirements: 8.1, 8.2, 8.3, 8.6_
  - [~] 14.4 Write unit tests for resource library
    - Test rejected file types, virus-scan failure handling, Premium-only access block, version replacement
    - _Requirements: 4.5, 8.4, 8.6, 8.7_

- [ ] 15. Mzamo AI tutor
  - [~] 15.1 Implement `AIServiceInterface` and `OpenAIService` — build system prompt with CAPS constraint and subject context, call AI provider HTTP API, return `AIResponse` DTO within 10 seconds
    - Implement keyword classifier to detect and replace off-curriculum responses with redirect message
    - _Requirements: 7.1, 7.2_
  - [~] 15.2 Implement AI conversation context — Redis list `ai_session:{userId}:{date}` (TTL 86400s), prepend last 6 messages (3 exchanges) per request
    - Enforce Free-tier daily limit of 10 interactions via `ai_daily:{studentId}:{date}` Redis counter (TTL 86400s)
    - _Requirements: 7.3, 7.5_
  - [~] 15.3 Implement `AIService::rateResponse()` — persist rating, set `flagged = true` on ≤2 stars, notify Super_Admin, offer escalate-to-tutor action that opens a message thread
    - Log every interaction to `ai_interactions` including question, response, subject context, rating
    - _Requirements: 7.4, 7.6_
  - [~] 15.4 Implement `AIController` with routes: `POST /api/v1/ai/ask`, `POST /api/v1/ai/interactions/{id}/rate`
    - _Requirements: 7.1–7.6_
  - [~] 15.5 Write unit tests for AI integration
    - Test Free-tier rate limit block, off-curriculum redirect, flagging and Super_Admin notification
    - _Requirements: 7.2, 7.4, 7.5_

- [ ] 16. Payment and subscription system
  - [~] 16.1 Implement `PaymentService::initiatePayment()` — create pending `payments` row, build PayFast or Peach Payments signed redirect URL, return `{ payment_url, payment_id }`
    - _Requirements: 12.1, 12.2_
  - [~] 16.2 Implement `PaymentService::handleWebhook()` for PayFast (MD5 ITN signature + server-to-server validation) and Peach Payments (SHA-256 HMAC)
    - On success: update `payments.status = 'completed'`, upgrade `subscription_tier`, generate PDF invoice via Dompdf, send confirmation email
    - On failure: retain current tier, display error, offer retry; implement 7-day grace period for recurring failures then downgrade to Free
    - _Requirements: 12.2, 12.3, 12.4, 12.5, 12.8_
  - [~] 16.3 Write property test for subscription tier reflects payment outcome
    - **Property 12: Subscription Tier Reflects Payment Outcome**
    - **Validates: Requirements 12.3**
  - [~] 16.4 Implement `PaymentService::cancelSubscription()` — maintain Premium until billing period end, then auto-downgrade; write to audit log
    - Implement Super_Admin override endpoint `POST /api/v1/admin/subscriptions/override` with mandatory reason logged
    - _Requirements: 12.6, 12.7_
  - [~] 16.5 Implement `PaymentController` with routes: `POST /api/v1/payments/initiate`, `POST /api/v1/payments/webhook/payfast`, `POST /api/v1/payments/webhook/peach`, `GET /api/v1/payments/{id}/invoice`, `POST /api/v1/payments/cancel`
    - Invoice download restricted to owning user and Super_Admin
    - _Requirements: 12.1–12.8_
  - [~] 16.6 Write unit tests for payment system
    - Test invalid ITN signature rejection, grace-period boundary (day 7 vs day 8), invoice VAT calculation, cancel-then-access during period
    - _Requirements: 12.3, 12.4, 12.5, 12.7, 12.8_

- [ ] 17. Communication system
  - [~] 17.1 Implement direct messaging — `Message` model, `MessageService::send()`, `GET /api/v1/messages` and `POST /api/v1/messages`
    - Enforce student-to-student block: reject with explanation; allow Student↔Tutor only
    - Deliver as both in-platform notification and email when tutor messages student
    - _Requirements: 10.1, 10.2, 10.6_
  - [~] 17.2 Implement subject forum — `ForumPost`, `ForumReply` models; `ForumService::post()`, `ForumService::reply()`, `ForumService::upvote()`
    - Notify all subject tutors within 5 minutes of a new post; auto-hide posts flagged ≥3 times and alert Super_Admin within 1 hour
    - _Requirements: 10.3, 10.4, 10.8_
  - [~] 17.3 Implement `NotificationService::send()` and `NotificationService::broadcast()`
    - Automated notifications: exam deadline (7 days, 1 day), quiz completion reminder, new lesson in enrolled subject, badge awards
    - Super_Admin broadcast to all active users
    - _Requirements: 10.5, 10.7_
  - [~] 17.4 Write unit tests for communication system
    - Test student-to-student block, tutor notification on new forum post, flag auto-hide at count 3, Super_Admin broadcast
    - _Requirements: 10.2, 10.4, 10.7, 10.8_

- [ ] 18. Analytics and reporting
  - [~] 18.1 Implement `DashboardService` for each role:
    - Student: enrolled subjects, recommended lessons, upcoming deadlines, XP total, badge count, leaderboard position (`GET /api/v1/students/dashboard`)
    - Tutor: assigned subjects, lesson counts, pending marking, engagement metrics, forum activity (`GET /api/v1/tutors/dashboard`)
    - Parent: linked student's XP, badges, subject progress, quiz scores, exam deadlines (`GET /api/v1/parents/{id}/dashboard`)
    - _Requirements: 3.1, 4.1, 9.3_
  - [~] 18.2 Implement School_Admin analytics dashboard — active students, average quiz score per subject, subject enrolment distribution, daily active users (30 days), top 10 students (`GET /api/v1/admin/school/{id}/analytics`)
    - _Requirements: 9.1_
  - [~] 18.3 Implement Super_Admin analytics dashboard — platform-wide active users, revenue by tier, content engagement, system health (`GET /api/v1/admin/analytics`)
    - _Requirements: 9.2_
  - [~] 18.4 Implement report export — PDF and CSV generation for School_Admin and Super_Admin, completed within 30 seconds; retain analytics data minimum 3 years
    - _Requirements: 9.4, 9.5_
  - [~] 18.5 Implement low-performance alert — background job checks student subject averages; trigger notification to parent and tutor when average drops below 40% in any enrolled subject
    - _Requirements: 9.6_
  - [~] 18.6 Write property test for low-performance alert threshold
    - **Property 14: Low-Performance Alert Threshold**
    - **Validates: Requirements 9.6**
  - [~] 18.7 Write unit tests for analytics
    - Test export within 30s, school-admin scoped to own school only, parent read-only access
    - _Requirements: 9.1, 9.2, 9.4_

- [ ] 19. Multilingual and accessibility support
  - [~] 19.1 Implement i18n layer — locale files for English and Afrikaans under `resources/lang/{locale}/`; `LocaleMiddleware` that reads `preferred_lang` from user profile and applies to all page loads
    - Architecture must allow adding new locales without code changes to business logic
    - _Requirements: 16.1, 16.2_
  - [~] 19.2 Write property test for language preference round-trip
    - **Property 15: Language Preference Round-Trip**
    - **Validates: Requirements 16.2**
  - [~] 19.3 Apply WCAG 2.1 AA compliance to all view templates — add ARIA labels, ensure colour contrast ≥4.5:1, enable keyboard navigation throughout
    - All monetary values displayed in ZAR (R prefix); dates in DD Month YYYY format
    - _Requirements: 16.3, 16.4_
  - [~] 19.4 Implement low-bandwidth optimisation — lazy-load images, defer non-critical JS, serve compressed assets via Nginx `gzip`; ensure full functionality at 1 Mbps
    - _Requirements: 16.5_

- [~] 20. Checkpoint — Ensure analytics and multilingual tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [ ] 21. Student dashboard and frontend views
  - [~] 21.1 Implement Bootstrap 5 role-specific base layouts (`layouts/base.php`, `layouts/student.php`, `layouts/tutor.php`, `layouts/parent.php`, `layouts/school_admin.php`, `layouts/super_admin.php`)
    - Embed CSRF meta tag; load Alpine.js; set up Fetch API wrapper that attaches `X-CSRF-Token` header from meta tag
    - _Requirements: 15.1, 14.3_
  - [~] 21.2 Implement student views — `student/dashboard.php`, `student/lesson-view.php`, `student/quiz-attempt.php`, `student/exam-attempt.php`, `student/ai-chat.php`, `student/resources.php`, `student/leaderboard.php`, `student/profile.php`
    - Quiz timer: Alpine.js countdown that POSTs to submit endpoint on zero
    - Lesson progress: IntersectionObserver + scroll event → debounced PATCH to progress endpoint
    - _Requirements: 3.1, 3.3, 5.1, 5.6, 6.2, 7.3_
  - [~] 21.3 Implement tutor views — `tutor/dashboard.php`, `tutor/lesson-editor.php` (rich-text editor with LaTeX), `tutor/quiz-builder.php`, `tutor/marking.php`, `tutor/analytics.php`
    - _Requirements: 4.1, 4.2, 4.4, 6.5_
  - [~] 21.4 Implement shared views — `shared/notifications.php`, `shared/messages.php`, `shared/forum.php`, `shared/subscription-upgrade.php`
    - Gamification toast animation on badge award using Bootstrap `toast` component
    - _Requirements: 10.1–10.8, 11.3_

- [ ] 22. Platform health, security hardening, and operational features
  - [~] 22.1 Implement `GET /api/v1/health` endpoint — return HTTP 200 with DB connectivity, cache connectivity, and app version
    - Implement structured JSON error logging to `storage/logs/error.log` at WARNING+ level; expose log viewer to Super_Admin
    - _Requirements: 15.7, 15.8_
  - [~] 22.2 Implement POPIA compliance features — explicit consent checkbox at registration, `GET /api/v1/me/export` data export, soft-delete + 30-day hard-delete workflow, breach notification alert to Super_Admin within 15 minutes
    - _Requirements: 14.1_
  - [~] 22.3 Implement database automated backup script (`bin/backup.php`) — daily full MySQL dump to geographically separate storage, retain 30 days
    - _Requirements: 14.8_
  - [~] 22.4 Implement `ExternalServiceException` monitoring — Redis INCR counter; alert Super_Admin via email if AI provider or payment gateway unavailable for >60 seconds
    - _Requirements: 14.9_
  - [~] 22.5 Write `config/rbac.php` route-to-permission mapping for all defined endpoints; configure `SubscriptionMiddleware` tier checks for all premium/school routes
    - _Requirements: 2.1, 12.1_
  - [~] 22.6 Write integration tests for security hardening
    - Test CSRF token rejection (missing, empty, mismatched), SQL injection prevention (PDOException on raw string attempt), XSS output escaping, rate-limit 429 response
    - _Requirements: 14.3, 14.4, 14.5, 14.6_

- [~] 23. Final checkpoint — Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

## Notes

- Tasks marked with `*` are optional and can be skipped for a faster MVP build
- Each task references specific requirements for traceability
- PHP 8.2+ with PHPUnit 11 and Eris (eris/eris) for property-based testing
- Property tests require a minimum of 100 iterations each; tag format: `// Feature: mzamo-education-platform, Property {N}: {title}`
- All PDO queries must use named parameters — no raw string interpolation
- All user-supplied HTML must pass through HTMLPurifier before storage and rendering
- Payment webhook routes are exempt from CSRF middleware (use gateway signature verification instead)
- ClamAV sidecar service must be running before any file upload routes are tested

## Task Dependency Graph

```json
{
  "waves": [
    { "id": 0, "tasks": ["3.1", "3.2", "3.3"] },
    { "id": 1, "tasks": ["3.4", "3.6", "3.7", "3.8"] },
    { "id": 2, "tasks": ["3.5", "4.1", "6.1"] },
    { "id": 3, "tasks": ["4.2", "4.3", "6.2", "6.3", "7.1"] },
    { "id": 4, "tasks": ["4.4", "4.5", "4.6", "4.7", "4.8", "4.9", "6.4", "7.2"] },
    { "id": 5, "tasks": ["4.10", "4.11", "6.5", "7.3", "8.1"] },
    { "id": 6, "tasks": ["8.2", "8.3", "9.1", "12.1"] },
    { "id": 7, "tasks": ["8.4", "8.5", "9.2", "9.3", "12.2", "12.3"] },
    { "id": 8, "tasks": ["8.6", "9.4", "9.5", "9.6", "12.4", "12.5"] },
    { "id": 9, "tasks": ["9.7", "9.8", "11.1", "12.6", "12.7", "14.1"] },
    { "id": 10, "tasks": ["9.9", "11.2", "12.8", "14.2", "15.1"] },
    { "id": 11, "tasks": ["11.3", "11.4", "14.3", "15.2", "16.1"] },
    { "id": 12, "tasks": ["11.5", "11.6", "14.4", "15.3", "16.2"] },
    { "id": 13, "tasks": ["11.7", "15.4", "16.3", "17.1", "18.1"] },
    { "id": 14, "tasks": ["15.5", "16.4", "17.2", "18.2", "18.3"] },
    { "id": 15, "tasks": ["16.5", "16.6", "17.3", "18.4", "18.5", "19.1"] },
    { "id": 16, "tasks": ["17.4", "18.6", "18.7", "19.2", "19.3", "21.1"] },
    { "id": 17, "tasks": ["19.4", "21.2", "21.3", "22.1", "22.5"] },
    { "id": 18, "tasks": ["21.4", "22.2", "22.3", "22.4"] },
    { "id": 19, "tasks": ["22.6"] }
  ]
}
```
