<?php

declare(strict_types=1);

/**
 * Application configuration.
 *
 * Values are read from the environment (see .env.example) with sensible
 * development defaults.
 */
return [
    'name'    => env('APP_NAME', 'Mzamo'),
    'env'     => env('APP_ENV', 'production'),
    'debug'   => filter_var(env('APP_DEBUG', 'false'), FILTER_VALIDATE_BOOL),
    'url'     => env('APP_URL', 'http://localhost:8080'),
    'version' => env('APP_VERSION', '0.1.0'),
    'locale'  => env('APP_LOCALE', 'en'),
];
