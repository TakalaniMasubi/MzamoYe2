<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Router — maps URI + HTTP method to Controller/action, resolves the
 * permission code used by RBACMiddleware, and dispatches the matched
 * route through an ordered middleware stack before invoking the controller.
 *
 * Usage (registration):
 *   $router = new Router();
 *   $router->add('GET', '/api/v1/lessons', LessonController::class, 'index', 'lessons.view');
 *
 * Usage (middleware per route):
 *   $router->get('/api/v1/lessons', LessonController::class, 'index', 'lessons.view')
 *          ->middleware([RateLimitMiddleware::class, AuthMiddleware::class]);
 *
 * Usage (route groups with shared middleware):
 *   $router->group(['middleware' => [AuthMiddleware::class, RBACMiddleware::class]], function ($r) {
 *       $r->get('/api/v1/lessons', LessonController::class, 'index', 'lessons.view');
 *   });
 *
 * Usage (resolution only — returns match metadata without executing):
 *   $match = $router->dispatch('GET', '/api/v1/lessons');
 *   // ['controller' => LessonController::class, 'action' => 'index',
 *   //  'params' => [], 'permission' => 'lessons.view', 'middleware' => [...]]
 *
 * Usage (full HTTP dispatch — resolves, runs middleware stack, invokes controller):
 *   $router->run('GET', '/api/v1/lessons/42', $container);
 *
 * dispatch() return values:
 *   - Matched route array on success
 *   - ['status' => 404] when no registered pattern matches the URI
 *   - ['status' => 405, 'allowed' => ['GET', 'POST', …]] when the URI matches
 *     but not the requested HTTP method
 *
 * Requirements: 15.2
 */
class Router
{
    /**
     * Registered routes indexed by [pattern => [METHOD => route_definition]].
     *
     * @var array<string, array<string, array{
     *     controller: string,
     *     action: string,
     *     permission: string,
     *     middleware: list<string>
     * }>>
     */
    private array $routes = [];

    /**
     * Middleware stack inherited by all routes registered inside a group() call.
     *
     * @var list<string>
     */
    private array $groupMiddleware = [];

    // -------------------------------------------------------------------------
    // Registration
    // -------------------------------------------------------------------------

    /**
     * Register a route.
     *
     * @param string        $method      HTTP method (GET, POST, PUT, PATCH, DELETE)
     * @param string        $pattern     URI pattern, e.g. /api/v1/lessons/{id}
     * @param string        $controller  Fully-qualified controller class name
     * @param string        $action      Controller method name
     * @param string        $permission  RBAC permission code, e.g. lessons.view
     *                                   Empty string means "no auth/permission check"
     * @param list<string>  $middleware  Ordered middleware class names for this route
     * @return RouteEntry   Fluent entry object so callers can chain ->middleware([...])
     */
    public function add(
        string $method,
        string $pattern,
        string $controller,
        string $action,
        string $permission = '',
        array  $middleware = []
    ): RouteEntry {
        $method = strtoupper($method);

        $this->routes[$pattern][$method] = [
            'controller' => $controller,
            'action'     => $action,
            'permission' => $permission,
            'middleware' => array_values(array_merge($this->groupMiddleware, $middleware)),
        ];

        // Return a fluent entry so callers can append middleware after the fact.
        return new RouteEntry($this->routes[$pattern][$method]);
    }

    /**
     * Register a group of routes that share a common middleware stack.
     *
     * @param array{middleware?: list<string>} $attributes
     * @param callable(Router): void           $callback
     */
    public function group(array $attributes, callable $callback): void
    {
        $previousGroup        = $this->groupMiddleware;
        $this->groupMiddleware = array_values(array_merge(
            $this->groupMiddleware,
            $attributes['middleware'] ?? []
        ));

        $callback($this);

        $this->groupMiddleware = $previousGroup;
    }

    // -------------------------------------------------------------------------
    // Resolution
    // -------------------------------------------------------------------------

    /**
     * Resolve (but do not execute) a request.
     *
     * @param  string $method HTTP method
     * @param  string $uri    Request URI, leading slash required, query string stripped
     * @return array{
     *     controller: string,
     *     action: string,
     *     params: array<string, string>,
     *     permission: string,
     *     middleware: list<string>
     * }|array{status: 404}|array{status: 405, allowed: list<string>}
     */
    public function dispatch(string $method, string $uri): array
    {
        $method = strtoupper($method);
        $uri    = $this->normaliseUri($uri);

        $methodMismatch = false;
        $allowedMethods = [];

        foreach ($this->routes as $pattern => $methodMap) {
            $regex = $this->patternToRegex($pattern);

            if (!preg_match($regex, $uri, $matches)) {
                continue;
            }

            // URI pattern matched — check method.
            if (!isset($methodMap[$method])) {
                $methodMismatch = true;
                $allowedMethods = array_merge($allowedMethods, array_keys($methodMap));
                continue;
            }

            $route  = $methodMap[$method];
            $params = $this->extractNamedParams($matches);

            return [
                'controller' => $route['controller'],
                'action'     => $route['action'],
                'params'     => $params,
                'permission' => $route['permission'],
                'middleware' => $route['middleware'],
            ];
        }

        if ($methodMismatch) {
            return [
                'status'  => 405,
                'allowed' => array_values(array_unique($allowedMethods)),
            ];
        }

        return ['status' => 404];
    }

    // -------------------------------------------------------------------------
    // Full HTTP dispatch
    // -------------------------------------------------------------------------

    /**
     * Resolve the route, run its middleware stack, then invoke Controller::action.
     *
     * The $container callable receives a class name and returns the instantiated
     * object (dependency injection).  If $container is null, the class is
     * instantiated with `new $class()`.
     *
     * Middleware classes must implement MiddlewareInterface:
     *   handle(array $request, callable $next): mixed
     *
     * The $request array passed through the pipeline is:
     *   [
     *     'method'     => string,
     *     'uri'        => string,
     *     'params'     => array<string, string>,
     *     'permission' => string,
     *     'body'       => array,   // decoded JSON / POST body
     *     'query'      => array,   // $_GET
     *   ]
     *
     * @param  string        $method    HTTP method
     * @param  string        $uri       Raw request URI (query string allowed)
     * @param  callable|null $container DI factory: fn(string $class): object
     * @return mixed         Whatever the controller action returns
     * @throws \RuntimeException on 404 or 405
     */
    public function run(string $method, string $uri, ?callable $container = null): mixed
    {
        $match = $this->dispatch($method, $uri);

        if (isset($match['status'])) {
            if ($match['status'] === 405) {
                throw new \RuntimeException(
                    'Method Not Allowed. Allowed: ' . implode(', ', $match['allowed']),
                    405
                );
            }
            throw new \RuntimeException('Not Found', 404);
        }

        $resolve = $container ?? static fn(string $class) => new $class();

        // Build the $request context array.
        $request = [
            'method'     => strtoupper($method),
            'uri'        => $this->normaliseUri($uri),
            'params'     => $match['params'],
            'permission' => $match['permission'],
            'body'       => $this->parseBody(),
            'query'      => $_GET,
        ];

        // Build the pipeline: middleware wraps middleware wraps … controller.
        $controllerClass  = $match['controller'];
        $controllerAction = $match['action'];

        $core = function (array $req) use ($resolve, $controllerClass, $controllerAction): mixed {
            $controller = $resolve($controllerClass);
            return $controller->{$controllerAction}($req);
        };

        $pipeline = array_reduce(
            array_reverse($match['middleware']),
            static function (callable $next, string $middlewareClass) use ($resolve): callable {
                return static function (array $req) use ($resolve, $middlewareClass, $next): mixed {
                    /** @var MiddlewareInterface $mw */
                    $mw = $resolve($middlewareClass);
                    return $mw->handle($req, $next);
                };
            },
            $core
        );

        return $pipeline($request);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Strip the query string and trailing slash (except root "/") from the URI.
     */
    private function normaliseUri(string $uri): string
    {
        // Strip query string
        $pos = strpos($uri, '?');
        if ($pos !== false) {
            $uri = substr($uri, 0, $pos);
        }

        // Strip trailing slash (but not root)
        if ($uri !== '/' && str_ends_with($uri, '/')) {
            $uri = rtrim($uri, '/');
        }

        return $uri;
    }

    /**
     * Convert a URI pattern with {param} placeholders to a named-capture
     * regex, anchored at both ends.
     *
     * e.g. /api/v1/lessons/{id}  →  #^/api/v1/lessons/(?P<id>[^/]+)$#
     */
    private function patternToRegex(string $pattern): string
    {
        // Escape everything except the placeholder markers {}
        $escaped = preg_replace_callback(
            '/\{(\w+)\}/',
            fn(array $m) => '__PLACEHOLDER_' . $m[1] . '__',
            $pattern
        );

        $escaped = preg_quote($escaped, '#');

        // Restore placeholders as named capture groups
        $regex = preg_replace(
            '/__PLACEHOLDER_(\w+)__/',
            '(?P<$1>[^/]+)',
            $escaped
        );

        return '#^' . $regex . '$#';
    }

    /**
     * Extract only string-keyed (named) captures from a preg_match result,
     * casting all values to strings.
     *
     * @param  array<int|string, mixed> $matches
     * @return array<string, string>
     */
    private function extractNamedParams(array $matches): array
    {
        $params = [];
        foreach ($matches as $key => $value) {
            if (is_string($key)) {
                $params[$key] = (string) $value;
            }
        }
        return $params;
    }

    /**
     * Parse the request body from php://input (JSON) or $_POST (form).
     *
     * @return array<string, mixed>
     */
    private function parseBody(): array
    {
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';

        if (str_contains($contentType, 'application/json')) {
            $raw = file_get_contents('php://input');
            if ($raw === false || $raw === '') {
                return [];
            }
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }

        return $_POST;
    }

    // -------------------------------------------------------------------------
    // Convenience shorthand methods
    // -------------------------------------------------------------------------

    public function get(string $pattern, string $controller, string $action, string $permission = ''): RouteEntry
    {
        return $this->add('GET', $pattern, $controller, $action, $permission);
    }

    public function post(string $pattern, string $controller, string $action, string $permission = ''): RouteEntry
    {
        return $this->add('POST', $pattern, $controller, $action, $permission);
    }

    public function put(string $pattern, string $controller, string $action, string $permission = ''): RouteEntry
    {
        return $this->add('PUT', $pattern, $controller, $action, $permission);
    }

    public function patch(string $pattern, string $controller, string $action, string $permission = ''): RouteEntry
    {
        return $this->add('PATCH', $pattern, $controller, $action, $permission);
    }

    public function delete(string $pattern, string $controller, string $action, string $permission = ''): RouteEntry
    {
        return $this->add('DELETE', $pattern, $controller, $action, $permission);
    }
}
