<?php

declare(strict_types=1);

/**
 * Web Route Definitions — server-rendered page routes
 *
 * These routes serve HTML views through the MVC Controller → View pipeline.
 * They are intentionally minimal at this stage; most business logic is exposed
 * through the API (routes/api.php) and consumed by the Bootstrap 5 frontend
 * via Fetch/AJAX.
 *
 * Route permission codes for web routes follow the same {resource}.{action}
 * convention as API routes.  Public routes (login page, registration, landing)
 * carry an empty permission string and are exempt from RBAC checks.
 *
 * Requirements: 15.2
 */

use App\Controllers\Web\HomeController;
use App\Controllers\Web\AuthController;
use App\Controllers\Web\DashboardController;
use App\Controllers\Web\LessonController;
use App\Controllers\Web\QuizController;
use App\Controllers\Web\ExamController;
use App\Controllers\Web\ResourceController;
use App\Controllers\Web\ProfileController;
use App\Controllers\Web\AdminController;

// =============================================================================
// Public pages — no auth required
// =============================================================================
$router->get('/',                HomeController::class, 'index',    '');
$router->get('/register',        AuthController::class, 'register', '');
$router->post('/register',       AuthController::class, 'store',    '');
$router->get('/login',           AuthController::class, 'login',    '');
$router->post('/login',          AuthController::class, 'attempt',  '');
$router->get('/logout',          AuthController::class, 'logout',   '');
$router->get('/forgot-password', AuthController::class, 'forgot',   '');
$router->post('/forgot-password',AuthController::class, 'sendReset','');
$router->get('/reset-password',  AuthController::class, 'reset',    '');
$router->post('/reset-password', AuthController::class, 'doReset',  '');
$router->get('/verify-otp',      AuthController::class, 'verifyOtp','');
$router->post('/verify-otp',     AuthController::class, 'doVerify', '');

// =============================================================================
// Student area
// =============================================================================
$router->get('/dashboard',              DashboardController::class, 'student', 'dashboard.student');
$router->get('/subjects',               LessonController::class,    'subjects','subjects.view');
$router->get('/lessons/{id}',           LessonController::class,    'show',    'lessons.view');
$router->get('/quizzes/{id}',           QuizController::class,      'show',    'quiz.view');
$router->get('/quizzes/{id}/attempt',   QuizController::class,      'attempt', 'quiz.attempt');
$router->get('/exams/{id}',             ExamController::class,      'show',    'exam.view');
$router->get('/exams/{id}/start',       ExamController::class,      'start',   'exam.attempt');
$router->get('/resources',              ResourceController::class,  'index',   'resources.view');
$router->get('/resources/{id}',         ResourceController::class,  'show',    'resources.view');

// =============================================================================
// Tutor area
// =============================================================================
$router->get('/tutor/dashboard',                 DashboardController::class, 'tutor',         'dashboard.tutor');
$router->get('/tutor/lessons',                   LessonController::class,    'tutorIndex',    'lessons.view');
$router->get('/tutor/lessons/create',            LessonController::class,    'create',        'lessons.create');
$router->post('/tutor/lessons',                  LessonController::class,    'store',         'lessons.create');
$router->get('/tutor/lessons/{id}/edit',         LessonController::class,    'edit',          'lessons.edit');
$router->post('/tutor/lessons/{id}',             LessonController::class,    'update',        'lessons.edit');
$router->get('/tutor/resources/upload',          ResourceController::class,  'create',        'resources.create');
$router->post('/tutor/resources',                ResourceController::class,  'store',         'resources.create');

// =============================================================================
// Parent area
// =============================================================================
$router->get('/parent/dashboard', DashboardController::class, 'parent', 'dashboard.parent');

// =============================================================================
// School Admin area
// =============================================================================
$router->get('/school/dashboard',             AdminController::class, 'schoolDashboard', 'admin.school.analytics');
$router->get('/school/analytics',             AdminController::class, 'schoolAnalytics', 'admin.school.analytics');

// =============================================================================
// Super Admin area
// =============================================================================
$router->get('/admin/dashboard',              AdminController::class, 'superDashboard',        'admin.super.analytics');
$router->get('/admin/analytics',              AdminController::class, 'superAnalytics',         'admin.super.analytics');
$router->get('/admin/users',                  AdminController::class, 'users',                  'admin.users.role');
$router->post('/admin/users/{id}/role',       AdminController::class, 'assignRole',             'admin.users.role');
$router->post('/admin/subscriptions/override',AdminController::class, 'subscriptionOverride',   'admin.subscriptions.override');

// =============================================================================
// Shared / profile
// =============================================================================
$router->get('/profile',       ProfileController::class, 'show',   'auth.me');
$router->post('/profile',      ProfileController::class, 'update', 'auth.me');
