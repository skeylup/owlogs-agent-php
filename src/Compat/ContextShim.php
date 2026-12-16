<?php

declare(strict_types=1);

namespace Skeylup\OwlogsAgent\Compat;

use Illuminate\Support\Facades\Context;

/**
 * Thin compatibility wrapper around Laravel 11's `Illuminate\Support\Facades\Context`.
 *
 * Laravel 11+ shipped the Context facade for cross-job/request data
 * propagation. On Laravel 9 and 10 the facade does not exist, so calling
 * `Context::addHidden(...)` blows up at boot. This shim:
 *
 *   - Delegates every call to the real Context facade when it is available.
 *   - Falls back to a process-local static store otherwise.
 *
 * Laravel's Context travels with queued jobs on its own. For the polyfill the
 * provider does the same through the job payload (dehydrate() / hydrate()), so
 * that a job stays in the trace of whatever dispatched it on every version.
 */
final class ContextShim
{
    /** The payload key the polyfill travels under. */
    public const PAYLOAD_KEY = 'owlogs:context';

    /**
     * The hidden keys this agent writes. Only these are ever saved and put
     * back: the host application's own context is left alone.
     */
    private const OWNED_KEYS = [
        'trace_id', 'span_id', 'parent_span_id', 'origin',
        'app_name', 'app_env', 'app_url', 'git_sha',
        'uri', 'http_method', 'ip', 'user_agent', 'user_id', 'user_context', 'user_label',
        'route_name', 'route_action', 'request_input',
        'job_class', 'job_attempt', 'job_props', 'queue_name', 'connection_name',
        'command_name', 'command_args', 'scheduled_task',
        'duration_ms', 'measures', 'breadcrumbs',
        'livewire_calls', 'livewire_label', 'graphql_operations', 'graphql_label',
    ];

    /** @var array<string, mixed> */
    private static array $store = [];

    /** @var (callable(object): void)|null */
    private static $onHydrated = null;

    private static ?bool $available = null;

    /**
     * True when Laravel's Context facade is available (Laravel 11+).
     */
    public static function available(): bool
    {
        if (self::$available === null) {
            self::$available = class_exists(Context::class);
        }

        return self::$available;
    }

    public static function addHidden(string $key, mixed $value): void
    {
        if (self::available()) {
            Context::addHidden($key, $value);

            return;
        }

        self::$store[$key] = $value;
    }

    public static function addHiddenIf(string $key, mixed $value): void
    {
        if (self::available()) {
            Context::addHiddenIf($key, $value);

            return;
        }

        if (! array_key_exists($key, self::$store)) {
            self::$store[$key] = $value;
        }
    }

    public static function pushHidden(string $key, mixed $value): void
    {
        if (self::available()) {
            Context::pushHidden($key, $value);

            return;
        }

        $existing = self::$store[$key] ?? [];
        if (! is_array($existing)) {
            $existing = [$existing];
        }
        $existing[] = $value;
        self::$store[$key] = $existing;
    }

    /**
     * @template TDefault
     *
     * @param  TDefault  $default
     * @return mixed|TDefault
     */
    public static function getHidden(string $key, mixed $default = null): mixed
    {
        if (self::available()) {
            return Context::getHidden($key, $default);
        }

        return self::$store[$key] ?? $default;
    }

    public static function hasHidden(string $key): bool
    {
        if (self::available()) {
            return Context::hasHidden($key);
        }

        return array_key_exists($key, self::$store);
    }

    public static function forgetHidden(string $key): void
    {
        if (self::available()) {
            Context::forgetHidden($key);

            return;
        }

        unset(self::$store[$key]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function allHidden(): array
    {
        if (self::available()) {
            return Context::allHidden();
        }

        return self::$store;
    }

    /**
     * Register a callback to run when the context is restored from a queue job
     * payload, by Laravel or by hydrate() for the polyfill.
     */
    public static function hydrated(callable $callback): void
    {
        if (self::available()) {
            Context::hydrated($callback);

            return;
        }

        // One callback: the provider registers again with every new app.
        self::$onHydrated = $callback;
    }

    /**
     * The polyfill's values for a job payload. A value that cannot be encoded
     * is left out: it must never break the dispatch.
     *
     * @return array<string, mixed>
     */
    public static function dehydrate(): array
    {
        $values = self::$store;
        unset($values['measures'], $values['breadcrumbs']);

        return array_filter($values, static fn (mixed $value): bool => json_encode($value) !== false);
    }

    /**
     * Replace the polyfill's values with the ones of the job about to run.
     *
     * @param  array<string, mixed>  $values
     */
    public static function hydrate(array $values): void
    {
        self::$store = $values;

        if (self::$onHydrated !== null) {
            // The static methods are also callable on an instance.
            (self::$onHydrated)(new self);
        }
    }

    /**
     * The agent's values of the execution at hand, to put back once the one it
     * is about to run in the same process (sync job, nested command) is over.
     *
     * @return array<string, mixed>
     */
    public static function snapshot(): array
    {
        return array_intersect_key(self::allHidden(), array_flip(self::OWNED_KEYS));
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public static function restore(array $snapshot): void
    {
        foreach (self::OWNED_KEYS as $key) {
            self::forgetHidden($key);

            if (array_key_exists($key, $snapshot)) {
                self::addHidden($key, $snapshot[$key]);
            }
        }
    }

    /**
     * Test/CLI helper — wipe the polyfill store between requests when the
     * real Context facade is not handling the lifecycle for us. Idempotent.
     */
    public static function flushPolyfill(): void
    {
        self::$store = [];
    }
}
