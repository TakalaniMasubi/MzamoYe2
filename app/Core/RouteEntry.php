<?php

declare(strict_types=1);

namespace App\Core;

/**
 * RouteEntry — a fluent value object returned by Router::add() and its
 * shorthand variants (get, post, put, patch, delete).
 *
 * Allows per-route middleware to be appended after initial registration:
 *
 *   $router->get('/api/v1/lessons', LessonController::class, 'index', 'lessons.view')
 *          ->middleware([AuthMiddleware::class, RBACMiddleware::class]);
 *
 * Requirements: 15.2
 */
class RouteEntry
{
    /**
     * @param array{
     *     controller: string,
     *     action: string,
     *     permission: string,
     *     middleware: list<string>
     * } $definition Reference to the route definition array stored in Router.
     *                Passed by reference so middleware() mutations are reflected
     *                in the Router's internal state.
     */
    public function __construct(private array &$definition)
    {
    }

    /**
     * Append additional middleware class names to this route's stack.
     *
     * @param  list<string> $classes Fully-qualified middleware class names
     * @return static
     */
    public function middleware(array $classes): static
    {
        foreach ($classes as $class) {
            $this->definition['middleware'][] = $class;
        }
        return $this;
    }
}
