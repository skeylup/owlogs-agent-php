<?php

declare(strict_types=1);

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event as ScheduleEvent;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Octane\Events\TaskTerminated;
use Laravel\Octane\Events\WorkerStarting;
use Laravel\Octane\Events\WorkerStopping;
use Laravel\Octane\Facades\Octane;
use Skeylup\OwlogsAgent\Flushing\EndOfRequestPolicy;
use Skeylup\OwlogsAgent\Flushing\FlushPolicy;
use Skeylup\OwlogsAgent\Flushing\OctaneWindowPolicy;
use Skeylup\OwlogsAgent\Jobs\ShipBufferedLogsJob;
use Skeylup\OwlogsAgent\OwlogsAgentServiceProvider;
use Skeylup\OwlogsAgent\Tests\Support\Context;
use Skeylup\OwlogsAgent\Transport\FileLogBufferStore;
use Skeylup\OwlogsAgent\Transport\LogBufferStore;
use Skeylup\OwlogsAgent\Transport\RedisLogBufferStore;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

require_once __DIR__.'/../Fixtures/Octane/stubs.php';

beforeEach(function (): void {
    Context::flush();
});

function agentProvider(): OwlogsAgentServiceProvider
{
    return new OwlogsAgentServiceProvider(app());
}

function invokeProvider(string $method, mixed ...$arguments): mixed
{
    return (new ReflectionMethod(OwlogsAgentServiceProvider::class, $method))->invoke(agentProvider(), ...$arguments);
}

it('builds the buffer store named by the config', function (string $driver, string $class): void {
    config(['owlogs.transport.buffer_store' => $driver]);
    app()->forgetInstance(LogBufferStore::class);

    expect(app(LogBufferStore::class))->toBeInstanceOf($class);
})->with([
    'file' => ['file', FileLogBufferStore::class],
    'redis' => ['redis', RedisLogBufferStore::class],
    'anything else falls back to redis' => ['typo', RedisLogBufferStore::class],
]);

it('builds the flush policy from the override, else from the runtime', function (?string $override, bool $octane, string $class): void {
    config(['owlogs.transport.flush_strategy' => $override]);
    app()->forgetInstance(FlushPolicy::class);
    $octane ? $_SERVER['LARAVEL_OCTANE'] = '1' : null;

    try {
        expect(app(FlushPolicy::class))->toBeInstanceOf($class);
    } finally {
        unset($_SERVER['LARAVEL_OCTANE']);
    }
})->with([
    'forced octane' => ['octane', false, OctaneWindowPolicy::class],
    'forced end of request' => ['end_of_request', true, EndOfRequestPolicy::class],
    'detected octane' => [null, true, OctaneWindowPolicy::class],
    'detected fpm' => [null, false, EndOfRequestPolicy::class],
]);

it('keeps a user-defined owlogs channel and the other stack channels', function (): void {
    config([
        'logging.channels.owlogs' => ['driver' => 'single', 'path' => 'custom.log'],
        'logging.channels.stack.channels' => ['single'],
    ]);

    invokeProvider('registerLogChannel');
    invokeProvider('registerLogChannel');

    expect(config('logging.channels.owlogs'))->toBe(['driver' => 'single', 'path' => 'custom.log'])
        ->and(config('logging.channels.stack.channels'))->toBe(['single', 'owlogs']);
});

it('does not invent a stack channel', function (): void {
    config(['logging.channels.stack' => null]);

    invokeProvider('registerLogChannel');

    expect(config('logging.channels.stack'))->toBeNull();
});

it('registers nothing when the agent is disabled', function (): void {
    config(['owlogs.enabled' => false, 'logging.channels.owlogs' => null, 'logging.channels.stack.channels' => ['single']]);

    agentProvider()->boot();

    expect(config('logging.channels.stack.channels'))->toBe(['single']);
});

it('leaves the flush to nobody when the channel has no agent handler', function (): void {
    config(['logging.channels.owlogs' => ['driver' => 'single', 'path' => storage_path('logs/x.log')]]);
    Log::forgetChannel('owlogs');

    expect(invokeProvider('resolveRemoteHandler'))->toBeNull();

    invokeProvider('onRequestBoundary');
    invokeProvider('onWorkerStopping');
    invokeProvider('onTick');
});

it('flushes on the Octane events and on the Swoole tick', function (): void {
    Bus::fake();
    config([
        'owlogs.transport.flush_strategy' => 'octane',
        'owlogs.transport.octane.window_ms' => 60000,
        'owlogs.transport.octane.batch_count' => 1,
        'octane.server' => 'swoole',
    ]);
    app()->forgetInstance(FlushPolicy::class);
    Octane::$ticks = [];
    invokeProvider('registerOctaneFlushHooks');

    $handler = invokeProvider('resolveRemoteHandler');
    $handler->setStore($store = app(LogBufferStore::class));
    // Nothing leaves at write time: only the hooks under test may flush.
    $handler->setPolicy(new EndOfRequestPolicy);

    Event::dispatch(new WorkerStarting);
    expect(Octane::$ticks)->toHaveKey('owlogs-flush');

    foreach ([
        'request' => fn () => Event::dispatch(new RequestTerminated),
        'task' => fn () => Event::dispatch(new TaskTerminated),
        'tick' => Octane::$ticks['owlogs-flush'],
        'stop' => fn () => Event::dispatch(new WorkerStopping),
    ] as $name => $trigger) {
        // A stopping worker flushes even below the batch size.
        if ($name === 'stop') {
            config(['owlogs.transport.octane.batch_count' => 100]);
        }
        Log::channel('owlogs')->info($name);
        expect($store->size())->toBe(0);

        $trigger();

        expect(array_column($store->drain(10), 'message'))->toBe([$name]);
    }
});

/** Dispatch on the sync queue, which raises the same events as a worker. */
class OwlogsPropsJob implements ShouldQueue
{
    use InteractsWithQueue;

    public static bool $ran = false;

    public string $reference = 'INV-1';

    public array $lines = [1, 2];

    public ?object $client = null;

    public $tries = 3;

    public int $neverSet;

    public function handle(): void
    {
        self::$ran = true;
        Log::channel('owlogs')->info('inside job');
    }
}

class OwlogsEncryptedJob extends OwlogsPropsJob implements ShouldBeEncrypted {}

it('tags the rows of a job with its class and public scalar properties', function (): void {
    Bus::fake([ShipBufferedLogsJob::class]);
    OwlogsPropsJob::$ran = false;

    dispatch(new OwlogsPropsJob);

    $row = flushedRows('inside job')[0];

    expect(OwlogsPropsJob::$ran)->toBeTrue()
        ->and($row['job_class'])->toBe(OwlogsPropsJob::class)
        ->and(json_decode($row['job_props'], true))
        ->toMatchArray(['reference' => 'INV-1', 'lines' => [1, 2], 'client' => null])
        ->not->toHaveKeys(['tries', 'neverSet']);
});

it('runs a job whose properties cannot be read', function (string $class): void {
    Bus::fake([ShipBufferedLogsJob::class]);
    OwlogsPropsJob::$ran = false;

    // Turn PHP notices and warnings into exceptions, as a Laravel app does.
    set_error_handler(function (int $level, string $message, string $file = '', int $line = 0): bool {
        if (error_reporting() & $level) {
            throw new ErrorException($message, 0, $level, $file, $line);
        }

        return true;
    });

    try {
        dispatch(new $class);
    } finally {
        restore_error_handler();
    }

    expect(OwlogsPropsJob::$ran)->toBeTrue();
})->with([
    'uninitialized typed property' => OwlogsPropsJob::class,
    'encrypted payload' => OwlogsEncryptedJob::class,
]);

it('tags command rows, then measures and flushes when the command ends', function (): void {
    Bus::fake();
    config(['app.name' => 'Demo']);
    $input = new ArrayInput(['--force' => true]);

    Event::dispatch(new CommandStarting('app:sync', $input, new NullOutput));
    Log::channel('owlogs')->info('during command');

    expect(Context::getHidden('origin'))->toBe('cli')
        ->and(Context::getHidden('command_name'))->toBe('app:sync')
        ->and(Context::getHidden('command_args'))->toContain('--force')
        ->and(Context::getHidden('app_name'))->toBe('Demo');

    Event::dispatch(new CommandFinished('app:sync', $input, new NullOutput, 0));

    $row = app(LogBufferStore::class)->drain(10)[0];

    expect($row['message'])->toBe('during command')
        ->and($row['trace_id'])->toBeString()
        ->and($row['origin'])->toBe('cli')
        ->and(Context::getHidden('measures'))->toBeNull();
});

it('does not tag the long-running commands', function (): void {
    Event::dispatch(new CommandStarting('queue:work', new ArrayInput([]), new NullOutput));

    expect(Context::getHidden('command_name'))->toBeNull();

    Event::dispatch(new CommandFinished('queue:work', new ArrayInput([]), new NullOutput, 0));

    expect(Context::getHidden('duration_ms'))->toBeNull();
});

it('gives each scheduled task its own trace and clears it, however it ends', function (string $end): void {
    $task = Mockery::mock(ScheduleEvent::class);
    $task->shouldReceive('getSummaryForDisplay')->andReturn('reports:send');
    $task->command = 'reports:send';

    Event::dispatch(new ScheduledTaskStarting($task));

    expect(Context::getHidden('origin'))->toBe('schedule')
        ->and(Context::getHidden('scheduled_task'))->toBe('reports:send')
        ->and(Context::getHidden('trace_id'))->toBeString();

    Event::dispatch($end === 'failed'
        ? new ScheduledTaskFailed($task, new RuntimeException('nope'))
        : new ScheduledTaskSkipped($task));

    expect(Context::getHidden('trace_id'))->toBeNull()
        ->and(Context::getHidden('scheduled_task'))->toBeNull()
        ->and(Context::getHidden('measures'))->toBeNull();
})->with(['failed', 'skipped']);

it('does not hand one job the properties of the previous one', function (): void {
    Context::addHidden('job_props', ['reference' => 'INV-OLD']);
    $job = Mockery::mock(Job::class);
    $job->shouldReceive('resolveName')->andReturn('App\\Jobs\\NoProps');
    $job->shouldReceive('attempts')->andReturn(1);
    $job->shouldReceive('getQueue')->andReturn('default');
    // Laravel 11+ carries the dispatcher's context in the payload, older
    // versions keep it in the worker: either way it is not this job's.
    $job->shouldReceive('payload')->andReturn([
        'data' => [],
        'illuminate:log:context' => ['data' => [], 'hidden' => ['job_props' => serialize(['reference' => 'INV-OLD'])]],
    ]);

    Event::dispatch(new JobProcessing('redis', $job));

    expect(Context::getHidden('job_props'))->toBeNull();
});

it('tracks the memory of Octane requests unless turned off', function (bool $enabled): void {
    config(['owlogs.octane.memory_tracking' => $enabled]);
    // Wildcard listeners count too: compare before and after.
    $before = count(Event::getListeners(RequestReceived::class));

    invokeProvider('registerOctaneMemoryTracking');

    expect(count(Event::getListeners(RequestReceived::class)) - $before)->toBe($enabled ? 1 : 0);
})->with(['on' => true, 'off' => false]);
