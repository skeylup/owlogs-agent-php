<?php

declare(strict_types=1);

namespace Skeylup\OwlogsAgent\Tests\Support;

use Illuminate\Support\Facades\Context as LaravelContext;
use Skeylup\OwlogsAgent\Compat\ContextShim;

/**
 * Context for the tests, on every supported Laravel. The real facade exists
 * from Laravel 11; before that the agent keeps its hidden values in
 * {@see ContextShim}, so tests read and write the same store as the agent.
 */
final class Context
{
    public static function native(): bool
    {
        return class_exists(LaravelContext::class);
    }

    public static function addHidden(string $key, mixed $value): void
    {
        ContextShim::addHidden($key, $value);
    }

    public static function pushHidden(string $key, mixed $value): void
    {
        ContextShim::pushHidden($key, $value);
    }

    public static function getHidden(string $key, mixed $default = null): mixed
    {
        return ContextShim::getHidden($key, $default);
    }

    public static function forgetHidden(string $key): void
    {
        ContextShim::forgetHidden($key);
    }

    public static function flush(): void
    {
        if (self::native()) {
            LaravelContext::flush();
        }
        ContextShim::flushPolyfill();
    }

    /** @param array<string, mixed> $payload Laravel 11+ only (queue hydration). */
    public static function hydrate(array $payload): void
    {
        LaravelContext::hydrate($payload);
    }
}
