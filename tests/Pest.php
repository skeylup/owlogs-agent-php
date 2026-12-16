<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Monolog\Level;
use Monolog\LogRecord;
use Skeylup\OwlogsAgent\Handlers\RemoteHandlerV2;
use Skeylup\OwlogsAgent\Handlers\RemoteHandlerV3;
use Skeylup\OwlogsAgent\Tests\AutoRegisterDisabledTestCase;
use Skeylup\OwlogsAgent\Tests\TestCase;
use Skeylup\OwlogsAgent\Transport\LogBufferStore;

uses(TestCase::class)->in('Feature');
uses(TestCase::class)->in('Unit');
uses(AutoRegisterDisabledTestCase::class)->in('AutoRegisterDisabled');

uses()->beforeEach(function (): void {
    // Tests that hit the full pipeline must not depend on Redis being
    // available on the CI box, and must not leak the debounce marker
    // between tests.
    config(['owlogs.transport.buffer_store' => 'memory']);
    app()->forgetInstance(LogBufferStore::class);
    Cache::flush();
})->in('Feature', 'Unit');

/**
 * Monolog 3 (Laravel 10+, and late 9) has LogRecord and the Level enum; Monolog 2
 * (Laravel 8 / 9) has array records and Logger::* integers. The helpers below
 * build the right shape so the same tests run on both.
 */
/** Livewire 3+ ships ComponentHookRegistry; Livewire 2 (Laravel 8/9) does not, so the hook is inert there. */
function livewireHooks(): bool
{
    return class_exists(\Livewire\ComponentHookRegistry::class);
}

/** Laravel 8's PendingCommand has no expectsOutputToContain(). */
function pendingCommandContains(): bool
{
    return method_exists(\Illuminate\Testing\PendingCommand::class, 'expectsOutputToContain');
}

/** Adds extra fields to a record: LogRecord::with() on Monolog 3, an array merge on Monolog 2. */
function withExtra(mixed $record, array $extra): mixed
{
    if (is_array($record)) {
        $record['extra'] = array_merge($record['extra'] ?? [], $extra);

        return $record;
    }

    return $record->with(extra: array_merge($record->extra, $extra));
}

function monolog3(): bool
{
    return class_exists(\Monolog\LogRecord::class);
}

/** A Monolog level by name ("Error"): a Level case on Monolog 3, an int on Monolog 2. */
function lvl(string $name): Level|int
{
    return monolog3()
        ? constant(Level::class.'::'.$name)
        : constant(\Monolog\Logger::class.'::'.strtoupper($name));
}

/**
 * @param  array<string, mixed>  $context
 * @param  array<string, mixed>  $extra
 */
function makeLogRecord(
    string $message = 'test',
    Level|int|null $level = null,
    array $context = [],
    array $extra = [],
    string $channel = 'owlogs',
    ?DateTimeImmutable $datetime = null,
): LogRecord|array {
    $level ??= lvl('Info');
    $datetime ??= new DateTimeImmutable;

    if (monolog3()) {
        return new LogRecord(datetime: $datetime, channel: $channel, level: $level, message: $message, context: $context, extra: $extra);
    }

    return [
        'message' => $message,
        'context' => $context,
        'level' => $level,
        'level_name' => \Monolog\Logger::getLevelName($level),
        'channel' => $channel,
        'datetime' => $datetime,
        'extra' => $extra,
    ];
}

/** The agent's Monolog handler for the installed Monolog generation. */
function makeRemoteHandler(mixed ...$arguments): RemoteHandlerV2|RemoteHandlerV3
{
    return monolog3() ? new RemoteHandlerV3(...$arguments) : new RemoteHandlerV2(...$arguments);
}

/**
 * Flush the buffered records (end of request) and return what reached the
 * store, optionally filtered on a message prefix. Call Bus::fake() first:
 * with the sync queue the ship job would otherwise drain the store right away.
 *
 * @return list<array<string, mixed>>
 */
function flushedRows(string $prefix = ''): array
{
    app()->terminate();

    return array_values(array_filter(
        app(LogBufferStore::class)->drain(1000),
        fn (array $row): bool => str_starts_with((string) ($row['message'] ?? ''), $prefix),
    ));
}
