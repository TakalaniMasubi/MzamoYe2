<?php

declare(strict_types=1);

namespace App\Core;

use Closure;
use ReflectionClass;
use ReflectionNamedType;
use RuntimeException;

/**
 * Container — a minimal dependency-injection container with singleton bindings
 * and constructor autowiring.
 *
 * Two ways to register services:
 *   $c->singleton(Redis::class, fn(Container $c) => new Redis());   // lazy factory
 *   $c->instance(Foo::class, $existingFoo);                         // pre-built object
 *
 * Resolution:
 *   $c->get(SomeService::class);   // returns the shared instance, autowiring deps
 *   $c->make(SomeController::class); // build (autowiring), NOT cached as singleton
 *
 * make() is used by the Router to instantiate controllers/middleware per request,
 * pulling their constructor dependencies from the shared singleton bindings.
 */
class Container
{
    /** @var array<string, Closure(Container): object> */
    private array $factories = [];

    /** @var array<string, object> */
    private array $instances = [];

    /**
     * Register a lazily-instantiated shared binding.
     *
     * @param Closure(Container): object $factory
     */
    public function singleton(string $id, Closure $factory): void
    {
        $this->factories[$id] = $factory;
        unset($this->instances[$id]);
    }

    /**
     * Register an already-constructed shared instance.
     */
    public function instance(string $id, object $instance): void
    {
        $this->instances[$id] = $instance;
    }

    public function has(string $id): bool
    {
        return isset($this->instances[$id]) || isset($this->factories[$id]);
    }

    /**
     * Resolve a shared instance. Registered factories run once and are cached;
     * unregistered classes are autowired and cached.
     */
    public function get(string $id): object
    {
        if (isset($this->instances[$id])) {
            return $this->instances[$id];
        }

        if (isset($this->factories[$id])) {
            return $this->instances[$id] = ($this->factories[$id])($this);
        }

        return $this->instances[$id] = $this->make($id);
    }

    /**
     * Build a fresh instance of $class, autowiring constructor dependencies from
     * the container. The result is NOT stored as a singleton.
     */
    public function make(string $class): object
    {
        if (!class_exists($class)) {
            throw new RuntimeException("Cannot resolve class: {$class}");
        }

        $reflection  = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();

        if ($constructor === null) {
            return new $class();
        }

        $args = [];
        foreach ($constructor->getParameters() as $param) {
            $type = $param->getType();

            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $args[] = $this->get($type->getName());
                continue;
            }

            if ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();
                continue;
            }

            throw new RuntimeException(
                "Cannot autowire parameter \${$param->getName()} of {$class}"
            );
        }

        return $reflection->newInstanceArgs($args);
    }
}
