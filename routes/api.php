<?php

declare(strict_types=1);

/**
 * API Route Definitions — /api/v1/*
 *
 * All routes are registered on the $router instance provided by the front
 * controller (public/index.php).  Each registration follows the convention:
 *
 *   $router->add(METHOD, PATTERN, Controller::class, 'action', 'permission.code');
 *
 * Permission code convention: {resource}.{action}
 *   - Empty string  → public route (no auth / no RBAC check)
 *   - Non-empty     → RBACMiddleware verifies the authenticated user holds
 *                     this permission before the controller is invoked.
 *
 * Requirements: 15.2
 */

use App\Controllers\Api\V1\AuthController;
use App\Controllers\Api\V1\SubjectController;
use App\Controllers\Api\V1\LessonController;
use App\Controllers\Api\V1\QuizController;
use App\Controllers\Api\V1\ExamController;
use App\Controllers\Api\V1\DashboardController;
use App\Controllers\Api\V1\MessageController;
use App\Controllers\Api\V1\AiController;
use App\Controllers\Api\V1\PaymentController;
use App\Controllers\Api\V1\AdminController;
use App\Controllers\Api\V1\ResourceController;
use App\Controllers\Api\V1\GamificationController;
use App\Controllers\Api\V1\HealthController;
use App\Controllers\Api\V1\UserController;

// =============================================================================
// Health check — public, no auth
// =============================================================================
$router->get('/api/v1/health', HealthController::class, 'check', '');

// =============================================================================
// Authentication — public routes (no RBAC check)
// =============================================================================
$router->post('/api/v1/auth/register',        AuthController::class, 'register',       '');
$router->post('/api/v1/auth/login',           AuthController::class, 'login',          '');
$router->post('/api/v1/auth/verify-otp',      AuthController::class, 'verifyOtp',      '');
$router->post('/api/v1/auth/forgot-password', AuthController::class, 'forgotPassword', '');
$router->post('/api/v1/auth/reset-password',  AuthController::class, 'resetPassword',  '');

// Authenticated auth actions
$router->post('/api/v1/auth/logout', AuthController::class, 'logout', 'auth.logout');
$router->get('/api/v1/auth/me',      AuthController::class, 'me',     'auth.me');

// =============================================================================
// Subjects
// =============================================================================
$router->get('/api/v1/subjects',                SubjectController::class, 'index',     'subjects.view');
$router->post('/api/v1/students/{id}/subjects', SubjectController::class, 'enrol',     'subjects.enrol');

// =============================================================================
// Lessons
// =============================================================================
$router->get('/api/v1/lessons',              LessonController::class, 'index',       'lessons.view');
$router->post('/api/v1/lessons',             LessonController::class, 'store',       'lessons.create');
$router->get('/api/v1/lessons/{id}',         LessonController::class, 'show',        'lessons.view');
$router->put('/api/v1/lessons/{id}',         LessonController::class, 'update',      'lessons.edit');
$router->patch('/api/v1/lessons/{id}/draft', LessonController::class, 'autosave',    'lessons.edit');

// Lesson progress (students) & analytics (tutors/admins)
$router->post('/api/v1/lessons/{id}/progress',  LessonController::class, 'trackProgress', 'lessons.progress');
$router->get('/api/v1/lessons/{id}/analytics',  LessonController::class, 'analytics',     'lessons.analytics');

// =============================================================================
// Quizzes
// =============================================================================
$router->get('/api/v1/quizzes/{id}',                           QuizController::class, 'show',         'quiz.view');
$router->post('/api/v1/quizzes/{id}/attempt',                  QuizController::class, 'startAttempt', 'quiz.attempt');
$router->put('/api/v1/quizzes/attempts/{attemptId}/answer',    QuizController::class, 'saveAnswer',   'quiz.attempt');
$router->post('/api/v1/quizzes/attempts/{attemptId}/submit',   QuizController::class, 'submit',       'quiz.attempt');
$router->get('/api/v1/quizzes/attempts/{attemptId}/result',    QuizController::class, 'result',       'quiz.view');

// =============================================================================
// Exams
// =============================================================================
$router->post('/api/v1/exams/{id}/start',                ExamController::class, 'start',       'exam.attempt');
$router->put('/api/v1/exams/submissions/{id}/answer',    ExamController::class, 'saveAnswer',  'exam.attempt');
$router->post('/api/v1/exams/submissions/{id}/submit',   ExamController::class, 'submit',      'exam.attempt');
$router->put('/api/v1/exams/submissions/{id}/grade',     ExamController::class, 'grade',       'exam.grade');

// =============================================================================
// Dashboards
// =============================================================================
$router->get('/api/v1/students/dashboard',         DashboardController::class, 'student',         'dashboard.student');
$router->get('/api/v1/tutors/dashboard',           DashboardController::class, 'tutor',           'dashboard.tutor');
$router->get('/api/v1/parents/{id}/dashboard',     DashboardController::class, 'parent',          'dashboard.parent');

// =============================================================================
// Admin analytics
// =============================================================================
$router->get('/api/v1/admin/school/{id}/analytics', AdminController::class, 'schoolAnalytics', 'admin.school.analytics');
$router->get('/api/v1/admin/analytics',             AdminController::class, 'superAnalytics',  'admin.super.analytics');

// =============================================================================
// Messaging
// =============================================================================
$router->get('/api/v1/messages',  MessageController::class, 'index', 'messages.view');
$router->post('/api/v1/messages', MessageController::class, 'store', 'messages.send');

// =============================================================================
// Mzamo AI
// =============================================================================
$router->post('/api/v1/ai/ask',                        AiController::class, 'ask',            'ai.ask');
$router->post('/api/v1/ai/interactions/{id}/rate',     AiController::class, 'rateInteraction', 'ai.rate');

// =============================================================================
// Payments — webhooks are public (signed by gateway); others require auth
// =============================================================================
$router->post('/api/v1/payments/initiate',           PaymentController::class, 'initiate',        'payments.initiate');
$router->post('/api/v1/payments/webhook/payfast',    PaymentController::class, 'webhookPayfast',  '');
$router->post('/api/v1/payments/webhook/peach',      PaymentController::class, 'webhookPeach',    '');
$router->get('/api/v1/payments/{id}/invoice',        PaymentController::class, 'invoice',         'payments.invoice');
$router->post('/api/v1/payments/cancel',             PaymentController::class, 'cancel',          'payments.cancel');

// =============================================================================
// Admin user management
// =============================================================================
$router->post('/api/v1/admin/users/{id}/role',             AdminController::class, 'assignRole',          'admin.users.role');
$router->post('/api/v1/admin/subscriptions/override',      AdminController::class, 'subscriptionOverride', 'admin.subscriptions.override');

// =============================================================================
// Gamification — XP history
// =============================================================================
$router->get('/api/v1/students/{id}/xp-history', GamificationController::class, 'xpHistory', 'gamification.xp.view');

// =============================================================================
// Resources
// =============================================================================
$router->get('/api/v1/resources',              ResourceController::class, 'index',    'resources.view');
$router->post('/api/v1/resources',             ResourceController::class, 'store',    'resources.create');
$router->get('/api/v1/resources/{id}/download', ResourceController::class, 'download', 'resources.download');

// =============================================================================
// User data export (POPIA right to access)
// =============================================================================
$router->get('/api/v1/me/export', UserController::class, 'exportData', 'user.export');
