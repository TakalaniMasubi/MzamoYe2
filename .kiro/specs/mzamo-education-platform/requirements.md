# Requirements Document

## Introduction

Mzamo is a comprehensive online learning platform purpose-built for South African Grade 12 students following the CAPS (Curriculum and Assessment Policy Statement) curriculum. The platform's tagline — "Empowering Every South African Learner To Succeed" — anchors every design decision in equity, accessibility, and measurable academic outcomes.

The system supports five distinct user roles (Student, Tutor, Parent, School Administrator, Super Administrator), 30+ CAPS-aligned subjects, a gamification engine, an AI-powered tutoring assistant (Mzamo AI), a multi-tier payment model, and enterprise-grade security. The architecture is PHP 8.2+ MVC with MySQL, Bootstrap frontend, and REST API, designed to scale from launch to millions of concurrent users and eventually from Grade R through university.

---

## Glossary

- **Platform**: The Mzamo web application as a whole.
- **Student**: A registered learner enrolled in Grade 12 CAPS studies on the Platform.
- **Tutor**: A registered educator who creates content, marks work, and provides academic support.
- **Parent**: A registered guardian who monitors a Student's progress on the Platform.
- **School_Admin**: A registered school administrator who manages a school's cohort, tutors, and licences.
- **Super_Admin**: A Takalani Technologies staff member with full platform-wide administrative access.
- **CAPS**: The South African Curriculum and Assessment Policy Statement for Grade 12.
- **Subject**: A CAPS-defined academic discipline available on the Platform (e.g., Mathematics, Life Sciences).
- **Lesson**: A discrete unit of structured learning content within a Subject, created by a Tutor.
- **Quiz**: A formative assessment with auto-graded questions attached to a Lesson or Subject.
- **Exam**: A summative, timed assessment that simulates an NSC (National Senior Certificate) examination paper.
- **Question_Bank**: The repository of all Quiz and Exam questions, tagged by Subject, topic, and difficulty.
- **Resource**: A downloadable or viewable file (PDF, video, audio, image) stored in the Resource_Library.
- **Resource_Library**: The centralised repository of Resources accessible to eligible users.
- **Mzamo_AI**: The platform's built-in AI tutoring assistant that answers academic questions in natural language.
- **XP**: Experience Points awarded to Students for completing learning activities; the primary gamification currency.
- **Badge**: A digital achievement awarded to a Student for reaching a defined milestone.
- **Leaderboard**: A ranked display of Students by XP within a class, school, or nationally.
- **Certificate**: A platform-generated digital document recognising a Student's achievement.
- **Subscription_Tier**: One of three plan levels — Free, Premium, or School — that govern feature access and pricing.
- **Payment_Gateway**: The third-party service (PayFast / Peach Payments) used to process subscription payments.
- **RBAC**: Role-Based Access Control — the mechanism enforcing which actions each role may perform.
- **2FA**: Two-Factor Authentication — a second identity verification step using OTP.
- **Audit_Log**: An immutable, timestamped record of security-relevant actions performed on the Platform.
- **Session**: A server-side authenticated PHP session linking a browser to an authenticated user.
- **Notification**: An in-platform or email/SMS alert sent to a user about a relevant event.
- **Forum**: A threaded discussion space within a Subject where Students and Tutors exchange academic questions and answers.
- **API**: The Platform's RESTful HTTP interface consumed by the frontend and future mobile clients.
- **MVC**: The Model-View-Controller architectural pattern used for the Platform's codebase.
- **Docker**: The containerisation technology used for deployment and local development environments.
- **OTP**: One-Time Password delivered via email or SMS for 2FA and password reset.
- **NSC**: National Senior Certificate — the South African Grade 12 qualification.
- **DBE**: Department of Basic Education — the South African government body that publishes the CAPS curriculum.

---

## Requirements

### Requirement 1: User Registration and Authentication

**User Story:** As a new user, I want to register an account and log in securely, so that I can access the Platform with the correct permissions for my role.

#### Acceptance Criteria

1. THE Platform SHALL provide a registration form that collects full name, email address, password, and role selection (Student, Tutor, Parent, School_Admin).
2. WHEN a user submits a registration form, THE Platform SHALL validate that the email address is unique, correctly formatted, and that the password is at least 8 characters containing at least one uppercase letter, one digit, and one special character.
3. IF the submitted email address already exists in the database, THEN THE Platform SHALL return a descriptive error message without revealing whether the account is active or suspended.
4. WHEN a user submits valid registration data, THE Platform SHALL hash the password using bcrypt with a minimum cost factor of 12 before persisting it to the database.
5. WHEN a Student registers, THE Platform SHALL prompt the Student to select their province and school, and to link a Parent email address (optional at registration, required within 7 days for users under 18).
6. WHEN a Tutor registers, THE Platform SHALL require submission of qualifications and subject expertise, and mark the account as pending until a Super_Admin approves it.
7. WHEN a user submits valid login credentials, THE Platform SHALL create a server-side Session and redirect the user to their role-specific dashboard.
8. IF a user submits incorrect credentials 5 consecutive times within 15 minutes, THEN THE Platform SHALL lock the account for 30 minutes and notify the registered email address.
9. WHEN a user enables 2FA, THE Platform SHALL generate a time-based OTP sent to the user's registered email address at every login, which must be entered within 5 minutes.
10. WHEN a user requests a password reset, THE Platform SHALL send a single-use OTP link to the registered email address that expires after 30 minutes.
11. WHEN a user's Session has been inactive for 60 minutes, THE Platform SHALL invalidate the Session and redirect the user to the login page.
12. THE Platform SHALL record every successful and failed authentication attempt in the Audit_Log, including timestamp, IP address, and user agent.

---

### Requirement 2: Role-Based Access Control (RBAC)

**User Story:** As a platform operator, I want each user role to access only the features and data they are authorised for, so that privacy, security, and operational integrity are maintained.

#### Acceptance Criteria

1. THE Platform SHALL enforce RBAC on every API endpoint and every server-side route, rejecting requests that do not match the required role permission.
2. WHEN an authenticated user attempts to access a route outside their role's permission set, THE Platform SHALL return an HTTP 403 response and log the attempt in the Audit_Log.
3. THE Platform SHALL define the following role hierarchy for permission inheritance: Super_Admin > School_Admin > Tutor > Parent > Student.
4. WHERE a School_Admin is active, THE Platform SHALL restrict the School_Admin's write permissions to users, content, and data belonging to their own school only.
5. THE Platform SHALL store all role and permission assignments in the database and allow Super_Admin to modify them without a code deployment.
6. WHEN a user's role is changed by a Super_Admin, THE Platform SHALL invalidate all existing Sessions for that user within 60 seconds.

---

### Requirement 3: Student Dashboard and Learning Experience

**User Story:** As a Student, I want a personalised dashboard that shows my subjects, progress, upcoming assessments, and achievements, so that I can manage my studies effectively.

#### Acceptance Criteria

1. WHEN a Student logs in, THE Platform SHALL display the Student's dashboard showing: enrolled subjects, today's recommended lessons, upcoming Quiz and Exam deadlines, current XP total, Badge count, and Leaderboard position.
2. THE Platform SHALL allow a Student to enrol in any CAPS Subject available on the Platform, subject to their Subscription_Tier limits.
3. WHEN a Student opens a Lesson, THE Platform SHALL record the start time, track reading or video-watching progress, and mark the Lesson as complete when the Student reaches the end.
4. WHEN a Student completes a Lesson, THE Platform SHALL award the configured XP value for that Lesson and update the Student's XP total in real time.
5. THE Platform SHALL display a Subject-level progress indicator showing the percentage of Lessons completed and the average Quiz score for each enrolled Subject.
6. WHEN a Student searches for a Lesson, Quiz, Resource, or Subject, THE Platform SHALL return results within 2 seconds ranked by relevance.
7. THE Platform SHALL support offline reading mode for Lesson content previously loaded on the device, synchronising progress when connectivity is restored.
8. WHERE the Student's Subscription_Tier is Free, THE Platform SHALL limit the Student to 3 enrolled Subjects and restrict access to Premium Resources and Mzamo_AI.

---

### Requirement 4: Tutor Dashboard and Content Management

**User Story:** As a Tutor, I want to create, organise, and publish high-quality CAPS-aligned learning content, so that Students can access well-structured lessons and assessments.

#### Acceptance Criteria

1. WHEN a Tutor logs in, THE Platform SHALL display the Tutor's dashboard showing: assigned subjects, published and draft Lesson counts, pending marking tasks, Student engagement metrics, and recent Forum activity.
2. THE Platform SHALL provide a rich-text editor for Tutors to create Lessons that supports headings, paragraphs, ordered/unordered lists, embedded images, embedded videos (URL-based), mathematical notation (LaTeX), and code blocks.
3. WHEN a Tutor publishes a Lesson, THE Platform SHALL validate that the Lesson is linked to at least one CAPS Subject, has a title, and contains a minimum of 200 words or equivalent content.
4. THE Platform SHALL allow a Tutor to create Quiz questions of the following types: multiple choice (single answer), multiple choice (multiple answers), true/false, short answer, and fill-in-the-blank.
5. WHEN a Tutor uploads a Resource to the Resource_Library, THE Platform SHALL accept PDF, MP4 (max 500 MB), MP3 (max 50 MB), PNG, JPG, and SVG file formats and reject all others with a descriptive error message.
6. THE Platform SHALL allow a Tutor to tag every piece of content with the relevant CAPS Subject, grade, topic, and difficulty level (Beginner, Intermediate, Advanced).
7. WHEN a Tutor saves a Lesson or Quiz as a draft, THE Platform SHALL persist the draft automatically every 60 seconds and allow the Tutor to restore any version from the last 10 auto-saves.
8. THE Platform SHALL provide Tutors with per-Lesson analytics showing: total views, average time on page, Quiz completion rate, and average Quiz score.

---

### Requirement 5: Quiz System

**User Story:** As a Student, I want to take short quizzes after lessons, so that I can test my understanding and receive immediate feedback.

#### Acceptance Criteria

1. WHEN a Student starts a Quiz, THE Platform SHALL display questions one at a time, record the Student's answer for each question, and prevent navigation back to previously answered questions unless the Tutor has enabled review mode.
2. WHEN a Student submits a Quiz, THE Platform SHALL calculate the score as (correct answers / total questions) × 100, persist the result, and display it to the Student immediately.
3. THE Platform SHALL display answer explanations for each question after Quiz submission, distinguishing correct answers from the Student's incorrect answers.
4. WHEN a Student completes a Quiz, THE Platform SHALL award the configured XP value for the Quiz and update the Student's XP total.
5. IF a Student attempts the same Quiz more than the configured maximum attempts (default: 3), THEN THE Platform SHALL block further attempts and display the best score achieved.
6. THE Platform SHALL support timed Quizzes; WHEN the timer reaches zero, THE Platform SHALL auto-submit the Quiz with the answers recorded up to that point.
7. THE Platform SHALL shuffle question order and answer options on each Quiz attempt to reduce answer sharing, unless the Tutor disables shuffling.
8. THE Platform SHALL allow Tutors to set a minimum pass mark per Quiz; WHEN a Student fails to reach the pass mark, THE Platform SHALL recommend specific Lessons for revision.

---

### Requirement 6: Exam System

**User Story:** As a Student, I want to practise full NSC-style examinations under timed, exam-like conditions, so that I am well-prepared for my final Grade 12 exams.

#### Acceptance Criteria

1. THE Platform SHALL provide NSC-style Exam papers for each CAPS Subject, structured to match the official DBE examination format including paper numbers, sections, and mark allocations.
2. WHEN a Student starts an Exam, THE Platform SHALL display a countdown timer set to the configured Exam duration (default: 3 hours), prevent tab switching, and log any detected tab-switch event in the Audit_Log.
3. WHEN the Exam timer reaches zero, THE Platform SHALL auto-submit all answered questions and close the Exam session.
4. THE Platform SHALL support both auto-graded Exam questions (multiple choice, fill-in-the-blank) and manual-grading-required questions (essays, structured responses) within the same Exam paper.
5. WHEN an Exam contains manual-grading-required questions, THE Platform SHALL assign the Exam submission to an available Tutor for marking within 48 hours of submission.
6. WHEN a Tutor submits marks for a manual-grading question, THE Platform SHALL notify the Student via in-platform Notification and email.
7. THE Platform SHALL generate a detailed Exam performance report per submission showing: total score, score per section, time spent per section, and comparison against the class average.
8. WHERE the Student's Subscription_Tier is Free, THE Platform SHALL limit the Student to 2 Exam attempts per Subject per month.

---

### Requirement 7: Mzamo AI Tutor

**User Story:** As a Student, I want to ask academic questions in plain language and receive helpful, curriculum-aligned explanations, so that I can get support at any time without waiting for a human Tutor.

#### Acceptance Criteria

1. WHEN a Student submits a question to Mzamo_AI, THE Platform SHALL send the question together with the current Subject context to the configured AI service and return a response within 10 seconds.
2. THE Platform SHALL constrain Mzamo_AI responses to CAPS-relevant academic content; WHEN a question is outside the CAPS curriculum scope, THE Platform SHALL return a polite redirect response and suggest relevant Subject resources.
3. THE Platform SHALL retain the conversation history for each Mzamo_AI session and make it available to the Student for the duration of their login Session.
4. WHEN a Student rates a Mzamo_AI response as unhelpful, THE Platform SHALL record the feedback, flag the interaction for Super_Admin review, and offer the Student the option to escalate to a human Tutor.
5. WHERE the Student's Subscription_Tier is Free, THE Platform SHALL limit Mzamo_AI interactions to 10 per day per Student.
6. THE Platform SHALL log every Mzamo_AI interaction, including the question, response, Subject context, and Student rating, in a dedicated AI interaction log accessible to Super_Admin.

---

### Requirement 8: Resource Library

**User Story:** As a Student or Tutor, I want to browse, search, and access a structured library of CAPS study materials, so that I can supplement my learning and teaching with quality resources.

#### Acceptance Criteria

1. THE Platform SHALL provide a searchable Resource_Library where all Resources are indexed by Subject, topic, grade, file type, and upload date.
2. WHEN a user searches the Resource_Library, THE Platform SHALL return matching results within 2 seconds, ranked by relevance score.
3. THE Platform SHALL support filtering of Resource_Library results by Subject, file type, Subscription_Tier access level, and date range.
4. WHEN a Tutor uploads a Resource, THE Platform SHALL virus-scan the file before making it available and reject any file that fails the scan with a descriptive error message.
5. THE Platform SHALL track the download count and view count for every Resource and display these metrics to Tutors and Super_Admin.
6. WHERE the Student's Subscription_Tier is Free, THE Platform SHALL restrict access to Resources tagged as Premium and display an upgrade prompt.
7. THE Platform SHALL support versioning for Resources; WHEN a Tutor uploads a new version of an existing Resource, THE Platform SHALL retain the previous version and mark the new version as current.

---

### Requirement 9: Analytics and Reporting

**User Story:** As a School_Admin or Super_Admin, I want comprehensive analytics on student performance, engagement, and platform usage, so that I can make data-informed decisions.

#### Acceptance Criteria

1. THE Platform SHALL provide a School_Admin dashboard that displays: total active students, average quiz score per subject, subject enrolment distribution, daily active users for the past 30 days, and top 10 performing students.
2. THE Platform SHALL provide a Super_Admin analytics dashboard that aggregates all school data and displays: platform-wide active users, revenue by Subscription_Tier, content engagement rates, and system health metrics.
3. WHEN a Parent logs in, THE Platform SHALL display their linked Student's: current XP total, Badge count, Subject progress percentages, recent Quiz scores, and upcoming Exam deadlines.
4. THE Platform SHALL generate exportable reports in PDF and CSV formats for School_Admin and Super_Admin within 30 seconds of the export request.
5. THE Platform SHALL retain analytics data for a minimum of 3 years and allow Super_Admin to query historical data by date range, school, subject, and user cohort.
6. WHEN a Student's average score across any enrolled Subject drops below 40%, THE Platform SHALL notify the Student's linked Parent and assigned Tutor via email and in-platform Notification within 24 hours.

---

### Requirement 10: Communication System

**User Story:** As any platform user, I want to communicate through structured channels — messaging, notifications, and forums — so that learning interactions are contextual, organised, and trackable.

#### Acceptance Criteria

1. THE Platform SHALL provide a direct messaging system allowing Students to message Tutors and Tutors to message Students, with all messages stored and retrievable.
2. THE Platform SHALL prevent direct Student-to-Student messaging on the Platform; WHEN a Student attempts to initiate a direct message to another Student, THE Platform SHALL reject the request and display an explanation.
3. THE Platform SHALL provide a Subject Forum for each Subject where Students and Tutors can post questions, replies, and upvotes in a threaded format.
4. WHEN a user posts in a Subject Forum, THE Platform SHALL notify all Tutors assigned to that Subject via in-platform Notification within 5 minutes.
5. THE Platform SHALL send automated Notifications to Students for: upcoming Exam deadlines (7 days before, 1 day before), Quiz completion reminders, new Lesson availability in enrolled Subjects, and Badge achievements.
6. WHEN a Tutor sends a message or Notification to a Student, THE Platform SHALL deliver it as both an in-platform Notification and an email to the Student's registered address.
7. THE Platform SHALL allow Super_Admin to broadcast a platform-wide announcement to all active users simultaneously.
8. IF a Forum post is flagged by 3 or more users as inappropriate, THEN THE Platform SHALL automatically hide the post and notify a Super_Admin for review within 1 hour.

---

### Requirement 11: Gamification Engine

**User Story:** As a Student, I want to earn points, badges, and recognition for my learning activities, so that I stay motivated and engaged with my studies.

#### Acceptance Criteria

1. THE Platform SHALL award XP to Students for the following activities: completing a Lesson (configurable per Lesson, default 10 XP), passing a Quiz (configurable per Quiz, default 20 XP), completing an Exam (50 XP), posting a helpful Forum answer (5 XP), and achieving a daily login streak (5 XP per day).
2. THE Platform SHALL define a Badge catalogue containing at minimum: First Lesson, 7-Day Streak, Quiz Master (10 Quizzes passed), Subject Champion (all Lessons in a Subject completed), Top 10 Leaderboard, and Full House (all enrolled Subjects completed for the term).
3. WHEN a Student meets the criteria for a Badge, THE Platform SHALL award the Badge immediately, display a congratulatory animation, and record the award timestamp.
4. THE Platform SHALL maintain Leaderboards at three scopes: class (students sharing a teacher), school, and national; each updated within 5 minutes of an XP-earning event.
5. WHEN a Student reaches a configurable XP threshold, THE Platform SHALL generate and deliver a digital Certificate of Achievement, downloadable as a PDF.
6. THE Platform SHALL display a Student's XP history as a timeline so the Student can see which activities contributed to their XP total.

---

### Requirement 12: Payment and Subscription System

**User Story:** As a new user, I want to choose a subscription plan and pay securely, so that I can access the features appropriate for my needs and budget.

#### Acceptance Criteria

1. THE Platform SHALL offer three Subscription_Tiers: Free (no payment required, limited features), Premium (individual monthly/annual payment, full feature access), and School (school-wide licence negotiated by School_Admin, all students and tutors in the school covered).
2. WHEN a user selects a paid Subscription_Tier, THE Platform SHALL redirect them to the Payment_Gateway (PayFast or Peach Payments) for payment processing and return them to the Platform upon success or failure.
3. WHEN the Payment_Gateway confirms a successful payment, THE Platform SHALL upgrade the user's Subscription_Tier immediately, record the transaction reference, and send a payment confirmation email.
4. IF the Payment_Gateway returns a payment failure, THEN THE Platform SHALL retain the user's current Subscription_Tier, display a descriptive error message, and offer retry options without requiring the user to re-enter their details.
5. THE Platform SHALL support recurring subscription billing; WHEN a recurring payment fails, THE Platform SHALL notify the subscriber via email and allow a 7-day grace period before downgrading the Subscription_Tier to Free.
6. THE Platform SHALL allow Super_Admin to issue manual subscription overrides (complimentary access, refunds, tier changes) with a mandatory reason recorded in the Audit_Log.
7. WHEN a user cancels a Premium subscription, THE Platform SHALL maintain Premium access until the end of the paid billing period, then downgrade to Free automatically.
8. THE Platform SHALL generate a VAT-compliant invoice in PDF format for every successful payment and make it available to the user within their account.

---

### Requirement 13: CAPS Subject Coverage

**User Story:** As a Student or Tutor, I want all 30+ CAPS Grade 12 subjects available on the Platform, so that no student is excluded based on subject choice.

#### Acceptance Criteria

1. THE Platform SHALL include the following subject groups at launch, each with at least one Lesson and one Quiz per subject:
   - **Languages (Home Language & First Additional Language):** Afrikaans, English, IsiZulu, IsiXhosa, Sesotho, Setswana, Sepedi, Tshivenda, Siswati, isiNdebele, Xitsonga
   - **Sciences:** Mathematics, Mathematical Literacy, Physical Sciences, Life Sciences
   - **Commerce:** Accounting, Business Studies, Economics
   - **Humanities:** History, Geography, Life Orientation
   - **Technology:** Information Technology, Computer Applications Technology, Engineering Graphics & Design
   - **Arts:** Visual Arts, Music, Dramatic Arts, Consumer Studies, Hospitality Studies
   - **Agricultural Sciences:** Agricultural Sciences, Agricultural Technology
2. WHEN a new CAPS Subject is added by a Super_Admin, THE Platform SHALL make it immediately available for Tutor content creation and Student enrolment without a code deployment.
3. THE Platform SHALL tag all content against the DBE-published CAPS topic list for each Subject, enabling Students to filter Lessons and Quizzes by specific CAPS topic.

---

### Requirement 14: Security and Data Protection

**User Story:** As a platform operator, I want the Platform to meet enterprise security standards and South African data protection law, so that user data is safe and the Platform is compliant.

#### Acceptance Criteria

1. THE Platform SHALL comply with the Protection of Personal Information Act (POPIA) requirements, including lawful basis for processing, data subject rights (access, correction, deletion), and breach notification within 72 hours.
2. THE Platform SHALL encrypt all data in transit using TLS 1.2 or higher and all sensitive data at rest (passwords, payment tokens) using AES-256 encryption.
3. THE Platform SHALL implement CSRF protection on every state-changing HTTP request by validating a cryptographically random token submitted with the request.
4. THE Platform SHALL implement protection against SQL injection by using parameterised queries exclusively; no raw user input SHALL be interpolated into SQL strings.
5. THE Platform SHALL implement protection against Cross-Site Scripting (XSS) by escaping all user-supplied content before rendering it in HTML responses.
6. THE Platform SHALL rate-limit API endpoints to a maximum of 100 requests per IP address per minute; WHEN the limit is exceeded, THE Platform SHALL return an HTTP 429 response.
7. THE Audit_Log SHALL record the following events: login (success and failure), logout, password change, role change, payment transaction, content publish/delete, and Super_Admin override actions — each entry including user ID, timestamp, IP address, and action detail.
8. THE Platform SHALL perform automated daily backups of the full MySQL database to a geographically separate storage location and retain backups for a minimum of 30 days.
9. WHEN a security vulnerability is detected by the Platform's monitoring system, THE Platform SHALL alert the Super_Admin via email within 15 minutes.

---

### Requirement 15: Platform Architecture and Performance

**User Story:** As a platform operator, I want the system built on a scalable, maintainable architecture, so that the Platform can grow from initial launch to millions of users without architectural rewrites.

#### Acceptance Criteria

1. THE Platform SHALL be implemented using the PHP 8.2+ MVC pattern with clearly separated Controllers, Models, Views, Routes, Middleware, Services, and Helpers directories.
2. THE Platform SHALL expose a RESTful API with versioned endpoints (e.g., `/api/v1/`) for all data operations, returning JSON responses conforming to a documented response envelope standard.
3. THE Platform SHALL include a Docker Compose configuration that brings up the full application stack (PHP-FPM, Nginx, MySQL, Redis) with a single `docker-compose up` command for local development.
4. THE Platform SHALL use Redis for Session storage and API response caching; WHEN cached data is more than 5 minutes old, THE Platform SHALL refresh the cache from the database.
5. THE Platform SHALL achieve a page load time of under 3 seconds at the 95th percentile for all dashboard views under a load of 1,000 concurrent users on the reference hardware specification.
6. THE Platform SHALL implement database query optimisation including indexed foreign keys, composite indexes on frequently queried column combinations, and query result pagination (maximum 50 records per page by default).
7. THE Platform SHALL log all PHP errors at WARNING level and above to a structured log file, and expose a log viewer to Super_Admin within the platform dashboard.
8. THE Platform SHALL include a health-check endpoint at `/api/v1/health` that returns HTTP 200 with database connectivity status, cache connectivity status, and application version.

---

### Requirement 16: Multilingual and Accessibility Support

**User Story:** As a South African student who may prefer a language other than English, I want the Platform interface to be available in my home language, so that language is not a barrier to my education.

#### Acceptance Criteria

1. THE Platform SHALL support interface localisation for at minimum English and Afrikaans at launch, with an architecture that allows additional South African official languages to be added without code changes to business logic.
2. WHEN a user selects a preferred language, THE Platform SHALL persist the preference to the user's profile and apply it to all subsequent page loads for that user.
3. THE Platform SHALL meet WCAG 2.1 Level AA accessibility standards for all publicly accessible pages, including keyboard navigability, sufficient colour contrast ratios (minimum 4.5:1 for normal text), and screen-reader-compatible ARIA labels.
4. THE Platform SHALL display all monetary values in South African Rand (ZAR) and all dates in the South African standard format (DD Month YYYY).
5. THE Platform SHALL be fully functional on low-bandwidth connections of 1 Mbps or above, achieved through image compression, lazy loading, and minified static assets.
