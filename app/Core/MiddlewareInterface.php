<?php

declare(strict_types=1);

namespace App\Core;

/**
 * MiddlewareInterface — contract for all middleware classes in the Mzamo
 * request pipeline.
 *
 * Each middleware receives the normalised $request context array and a $next
 * callable that invokes the rest of the pipeline.  Middleware must call
 * $next($request) to continue processing or return a response directly to
 * short-circuit the pipeline (e.g. 401, 403, 429).
 *
 * The $request array structure:
 *   [
 *     'method'     => string,              // Normalised HTTP method
 *     'uri'        => string,              // Normalised URI path
 *     'params'     => array<string,string>,// URI placeholder values
 *     'permission' => string,              // RBAC permission code for route
 *     'body'       => array,               // Decoded request body
 *     'query'      => array,               // $_GET parameters
 *   ]
 *
 * Requirements: 15.2
 */
interface MiddlewareInterface
{
    /**
     * Handle the request.
     *
     * @param  array<string, mixed> $request Normalised request context
     * @param  callable(array<string,mixed>): mixed $next Next handler in the pipeline
     * @return mixed Response value (controller return value or short-circuit response)
     */
    public function handle(array $request, callable $next): mixed;
}
