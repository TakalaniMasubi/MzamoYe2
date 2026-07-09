<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Router;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for Router.
 *
 * Covers:
 *   - Exact URI match
 *   - Parameterised URI match (single and multiple {param} segments)
 *   - 404 when no pattern matches
 *   - 405 when URI matches but HTTP method does not
 *   - Permission code is returned correctly
 *   - Query-string stripping
 *   - Trailing-slash normalisation
 *   - Case-insensitive HTTP method handling
 *
 * Requirements: 15.2
 */
class RouterTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        $this->router = new Router();
    }

    // =========================================================================
    // Exact match
    // =========================================================================

    public function test_exact_match_returns_correct_controller_and_action(): void
    {
        $this->router->get('/api/v1/health', 'HealthController', 'check', '');

        $result = $this->router->dispatch('GET', '/api/v1/health');

        $this->assertSame('HealthController', $result['controller']);
        $this->assertSame('check',            $result['action']);
        $this->assertSame([],                 $result['params']);
        $this->assertSame('',                 $result['permission']);
    }

    public function test_exact_match_post_route(): void
    {
        $this->router->post('/api/v1/auth/login', 'AuthController', 'login', '');

        $result = $this->router->dispatch('POST', '/api/v1/auth/login');

        $this->assertSame('AuthController', $result['controller']);
        $this->assertSame('login',          $result['action']);
        $this->assertSame([],               $result['params']);
    }

    // =========================================================================
    // Parameterised match — single placeholder
    // =========================================================================

    public function test_single_param_is_extracted_correctly(): void
    {
        $this->router->get('/api/v1/lessons/{id}', 'LessonController', 'show', 'lessons.view');

        $result = $this->router->dispatch('GET', '/api/v1/lessons/42');

        $this->assertSame('LessonController', $result['controller']);
        $this->assertSame('show',             $result['action']);
        $this->assertSame(['id' => '42'],     $result['params']);
        $this->assertSame('lessons.view',     $result['permission']);
    }

    public function test_single_param_with_string_value(): void
    {
        $this->router->get('/api/v1/subjects/{code}', 'SubjectController', 'show', 'subjects.view');

        $result = $this->router->dispatch('GET', '/api/v1/subjects/MATH');

        $this->assertSame(['code' => 'MATH'], $result['params']);
    }

    // =========================================================================
    // Parameterised match — multiple placeholders
    // =========================================================================

    public function test_multiple_params_are_all_extracted(): void
    {
        $this->router->get(
            '/api/v1/admin/school/{schoolId}/analytics',
            'AdminController',
            'schoolAnalytics',
            'admin.school.analytics'
        );

        $result = $this->router->dispatch('GET', '/api/v1/admin/school/7/analytics');

        $this->assertSame(['schoolId' => '7'], $result['params']);
    }

    public function test_route_with_two_params(): void
    {
        $this->router->put(
            '/api/v1/quizzes/attempts/{attemptId}/answer',
            'QuizController',
            'saveAnswer',
            'quiz.attempt'
        );

        $result = $this->router->dispatch('PUT', '/api/v1/quizzes/attempts/99/answer');

        $this->assertSame(['attemptId' => '99'], $result['params']);
    }

    public function test_mid_segment_placeholder(): void
    {
        $this->router->post(
            '/api/v1/ai/interactions/{id}/rate',
            'AiController',
            'rateInteraction',
            'ai.rate'
        );

        $result = $this->router->dispatch('POST', '/api/v1/ai/interactions/123/rate');

        $this->assertSame('AiController',       $result['controller']);
        $this->assertSame('rateInteraction',    $result['action']);
        $this->assertSame(['id' => '123'],      $result['params']);
    }

    // =========================================================================
    // 404 — no match
    // =========================================================================

    public function test_unregistered_uri_returns_404(): void
    {
        $this->router->get('/api/v1/lessons', 'LessonController', 'index', 'lessons.view');

        $result = $this->router->dispatch('GET', '/api/v1/nonexistent');

        $this->assertSame(404, $result['status']);
    }

    public function test_empty_router_returns_404(): void
    {
        $result = $this->router->dispatch('GET', '/api/v1/anything');

        $this->assertSame(404, $result['status']);
    }

    public function test_partial_path_does_not_match(): void
    {
        $this->router->get('/api/v1/lessons/{id}', 'LessonController', 'show', 'lessons.view');

        // "/api/v1/lessons" should NOT match "/api/v1/lessons/{id}"
        $result = $this->router->dispatch('GET', '/api/v1/lessons');

        $this->assertSame(404, $result['status']);
    }

    public function test_extra_segment_does_not_match(): void
    {
        $this->router->get('/api/v1/lessons/{id}', 'LessonController', 'show', 'lessons.view');

        $result = $this->router->dispatch('GET', '/api/v1/lessons/42/extra');

        $this->assertSame(404, $result['status']);
    }

    // =========================================================================
    // 405 — method mismatch
    // =========================================================================

    public function test_method_mismatch_returns_405(): void
    {
        $this->router->get('/api/v1/lessons', 'LessonController', 'index', 'lessons.view');

        $result = $this->router->dispatch('POST', '/api/v1/lessons');

        $this->assertSame(405, $result['status']);
    }

    public function test_405_includes_allowed_methods(): void
    {
        $this->router->get('/api/v1/lessons',  'LessonController', 'index', 'lessons.view');
        $this->router->post('/api/v1/lessons', 'LessonController', 'store', 'lessons.create');

        $result = $this->router->dispatch('DELETE', '/api/v1/lessons');

        $this->assertSame(405, $result['status']);
        $this->assertContains('GET',  $result['allowed']);
        $this->assertContains('POST', $result['allowed']);
    }

    public function test_put_on_get_only_route_returns_405(): void
    {
        $this->router->get('/api/v1/quizzes/{id}', 'QuizController', 'show', 'quiz.view');

        $result = $this->router->dispatch('PUT', '/api/v1/quizzes/5');

        $this->assertSame(405, $result['status']);
        $this->assertContains('GET', $result['allowed']);
    }

    // =========================================================================
    // Permission code resolution
    // =========================================================================

    public function test_public_route_has_empty_permission(): void
    {
        $this->router->post('/api/v1/auth/register', 'AuthController', 'register', '');

        $result = $this->router->dispatch('POST', '/api/v1/auth/register');

        $this->assertSame('', $result['permission']);
    }

    public function test_protected_route_returns_permission_code(): void
    {
        $this->router->get('/api/v1/admin/analytics', 'AdminController', 'superAnalytics', 'admin.super.analytics');

        $result = $this->router->dispatch('GET', '/api/v1/admin/analytics');

        $this->assertSame('admin.super.analytics', $result['permission']);
    }

    public function test_permission_code_with_dot_notation(): void
    {
        $this->router->get(
            '/api/v1/students/dashboard',
            'DashboardController',
            'student',
            'dashboard.student'
        );

        $result = $this->router->dispatch('GET', '/api/v1/students/dashboard');

        $this->assertSame('dashboard.student', $result['permission']);
    }

    public function test_two_routes_same_uri_different_methods_have_separate_permissions(): void
    {
        $this->router->get('/api/v1/messages',  'MessageController', 'index', 'messages.view');
        $this->router->post('/api/v1/messages', 'MessageController', 'store', 'messages.send');

        $get  = $this->router->dispatch('GET',  '/api/v1/messages');
        $post = $this->router->dispatch('POST', '/api/v1/messages');

        $this->assertSame('messages.view', $get['permission']);
        $this->assertSame('messages.send', $post['permission']);
    }

    // =========================================================================
    // URI normalisation
    // =========================================================================

    public function test_query_string_is_stripped_before_matching(): void
    {
        $this->router->get('/api/v1/subjects', 'SubjectController', 'index', 'subjects.view');

        $result = $this->router->dispatch('GET', '/api/v1/subjects?page=2&sort=name');

        $this->assertSame('SubjectController', $result['controller']);
        $this->assertSame('index',             $result['action']);
    }

    public function test_trailing_slash_is_stripped_before_matching(): void
    {
        $this->router->get('/api/v1/subjects', 'SubjectController', 'index', 'subjects.view');

        $result = $this->router->dispatch('GET', '/api/v1/subjects/');

        $this->assertSame('SubjectController', $result['controller']);
    }

    public function test_root_slash_is_not_stripped(): void
    {
        $this->router->get('/', 'HomeController', 'index', '');

        $result = $this->router->dispatch('GET', '/');

        $this->assertSame('HomeController', $result['controller']);
        $this->assertSame('index',          $result['action']);
    }

    // =========================================================================
    // HTTP method case-insensitivity
    // =========================================================================

    public function test_lowercase_method_is_accepted(): void
    {
        $this->router->get('/api/v1/health', 'HealthController', 'check', '');

        $result = $this->router->dispatch('get', '/api/v1/health');

        $this->assertSame('HealthController', $result['controller']);
    }

    public function test_mixed_case_method_is_accepted(): void
    {
        $this->router->post('/api/v1/auth/login', 'AuthController', 'login', '');

        $result = $this->router->dispatch('Post', '/api/v1/auth/login');

        $this->assertSame('AuthController', $result['controller']);
    }

    // =========================================================================
    // PATCH support
    // =========================================================================

    public function test_patch_route_matches_correctly(): void
    {
        $this->router->patch('/api/v1/lessons/{id}/draft', 'LessonController', 'autosave', 'lessons.edit');

        $result = $this->router->dispatch('PATCH', '/api/v1/lessons/77/draft');

        $this->assertSame('LessonController', $result['controller']);
        $this->assertSame('autosave',         $result['action']);
        $this->assertSame(['id' => '77'],     $result['params']);
        $this->assertSame('lessons.edit',     $result['permission']);
    }

    // =========================================================================
    // Convenience method shorthands
    // =========================================================================

    public function test_delete_shorthand_registers_route(): void
    {
        $this->router->delete('/api/v1/lessons/{id}', 'LessonController', 'destroy', 'lessons.edit');

        $result = $this->router->dispatch('DELETE', '/api/v1/lessons/5');

        $this->assertSame('LessonController', $result['controller']);
        $this->assertSame('destroy',          $result['action']);
    }

    // =========================================================================
    // Realistic full-stack route scenarios
    // =========================================================================

    public function test_payment_webhook_is_public_no_permission(): void
    {
        $this->router->post('/api/v1/payments/webhook/payfast', 'PaymentController', 'webhookPayfast', '');

        $result = $this->router->dispatch('POST', '/api/v1/payments/webhook/payfast');

        $this->assertSame('', $result['permission'], 'Webhook routes must be public (no permission)');
    }

    public function test_exam_grade_route_resolves_correctly(): void
    {
        $this->router->put(
            '/api/v1/exams/submissions/{id}/grade',
            'ExamController',
            'grade',
            'exam.grade'
        );

        $result = $this->router->dispatch('PUT', '/api/v1/exams/submissions/10/grade');

        $this->assertSame('ExamController', $result['controller']);
        $this->assertSame('grade',          $result['action']);
        $this->assertSame(['id' => '10'],   $result['params']);
        $this->assertSame('exam.grade',     $result['permission']);
    }

    public function test_resources_download_resolves_correctly(): void
    {
        $this->router->get(
            '/api/v1/resources/{id}/download',
            'ResourceController',
            'download',
            'resources.download'
        );

        $result = $this->router->dispatch('GET', '/api/v1/resources/55/download');

        $this->assertSame('ResourceController',  $result['controller']);
        $this->assertSame('download',            $result['action']);
        $this->assertSame(['id' => '55'],        $result['params']);
        $this->assertSame('resources.download',  $result['permission']);
    }

    public function test_admin_subscription_override_is_protected(): void
    {
        $this->router->post(
            '/api/v1/admin/subscriptions/override',
            'AdminController',
            'subscriptionOverride',
            'admin.subscriptions.override'
        );

        $result = $this->router->dispatch('POST', '/api/v1/admin/subscriptions/override');

        $this->assertSame('admin.subscriptions.override', $result['permission']);
    }
}
