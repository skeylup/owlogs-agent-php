<?php

declare(strict_types=1);

use Illuminate\Bus\Queueable;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event as ScheduleEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Skeylup\OwlogsAgent\Jobs\ShipBufferedLogsJob;
use Skeylup\OwlogsAgent\Measure;
use Skeylup\OwlogsAgent\Middleware\AddLogContext;
use Skeylup\OwlogsAgent\Tests\Support\Context;
use Skeylup\OwlogsAgent\Transport\LogBufferStore;
use Symfony\Component\HttpFoundation\Response;

/*
 * What is recorded after the last log line of a unit of work (request,
 * command, scheduled task, job) still reaches the server: the last buffered
 * row of the trace is amended when the outermost unit ends.
 */

if (trait_exists(WithConsoleEvents::class)) {
    uses(WithConsoleEvents::class);
}

final class UnitMeasuredJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(): void
    {
        Log::channel('owlogs')->info('inside job');
        Measure::track('job.work', fn () => null);
    }
}

final class UnitFailingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(): void
    {
        Measure::track('job.work', fn () => null);

        throw new RuntimeException('boom');
    }
}

final class UnitSilentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(): void {}
}

/** A queued job that runs sync jobs of its own. */
final class UnitDispatchingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(): void
    {
        unitFillBatch();
        dispatch_sync(new UnitSilentJob);

        expect(unitFlushed())->toBe(0);
    }
}

/** A batch's worth of rows, still under the handler's ceiling (twice that). */
function unitFillBatch(): void
{
    for ($i = 0; $i < 10; $i++) {
        unitLog('line '.$i);
    }
}

beforeEach(function (): void {
    Bus::fake([ShipBufferedLogsJob::class]);
    Context::flush();

    config([
        'database.default' => 'units',
        'database.connections.units' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'queue.default' => 'sync',
        'queue.connections.database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90],
        'queue.failed.driver' => 'null',
    ]);

    Schema::create('jobs', function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
});

function unitRequest(Closure $handle): void
{
    (new AddLogContext)->handle(Request::create('/orders', 'GET'), function () use ($handle) {
        $handle();

        return new Response('ok');
    });
}

/** @return list<string> */
function unitLabels(array $row): array
{
    return array_column((array) json_decode((string) $row['measures'], true), 'label');
}

function unitLog(string $message): void
{
    Log::channel('owlogs')->info($message);
}

/** What has already been flushed, without ending anything. */
function unitFlushed(): int
{
    return count(app(LogBufferStore::class)->drain(1000));
}

it('ships the measures and duration of a successful request on its last row', function (): void {
    unitRequest(function (): void {
        unitLog('first');
        unitLog('last');
        Measure::track('after.last.log', fn () => null);
    });

    $rows = flushedRows();

    expect(array_column($rows, 'message'))->toBe(['first', 'last']);
    expect($rows[0]['measures'])->toBeNull();
    expect($rows[0]['duration_ms'])->toBeNull();
    expect(unitLabels($rows[1]))->toBe(['after.last.log', 'request']);
    expect($rows[1]['duration_ms'])->toBeInt();
});

it('ships the measures of a successful command', function (): void {
    Artisan::command('units:run', function (): void {
        unitLog('in command');
        Measure::track('command.work', fn () => null);
    });

    Artisan::call('units:run');
    $rows = flushedRows();

    expect(array_column($rows, 'message'))->toBe(['in command']);
    expect(unitLabels($rows[0]))->toBe(['command.work', 'command']);
    expect(json_decode($rows[0]['measures'], true)[1]['meta'])->toBe(['command' => 'units:run']);
    expect($rows[0]['duration_ms'])->toBeInt();
});

it('ships the measures of a successful scheduled task', function (): void {
    $task = Mockery::mock(ScheduleEvent::class);
    $task->shouldReceive('getSummaryForDisplay')->andReturn('units-task');

    Event::dispatch(new ScheduledTaskStarting($task));
    unitLog('in task');
    Measure::track('task.work', fn () => null);
    Event::dispatch(new ScheduledTaskFinished($task, 0.1));

    $rows = flushedRows();

    expect(array_column($rows, 'message'))->toBe(['in task']);
    expect(unitLabels($rows[0]))->toBe(['task.work', 'scheduled_task']);
    expect($rows[0]['duration_ms'])->toBeInt();
});

it('gives a job its own measure and duration, after its last auto-log line', function (): void {
    dispatch_sync(new UnitMeasuredJob);
    $rows = flushedRows();
    $last = end($rows);

    expect($last['message'])->toBe('job.completed: UnitMeasuredJob');
    expect(unitLabels($last))->toBe(['job.work', 'job']);
    expect(json_decode($last['measures'], true)[1]['meta'])->toBe(['job' => UnitMeasuredJob::class]);
    expect($last['duration_ms'])->toBeInt();
});

it('flushes a queued job at its end and does not leak into the next one', function (): void {
    UnitMeasuredJob::dispatch()->onConnection('database');
    UnitMeasuredJob::dispatch()->onConnection('database');

    foreach ([1, 2] as $run) {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0]);

        $rows = app(LogBufferStore::class)->drain(100);
        $last = end($rows);

        expect($last['message'])->toBe('job.completed: UnitMeasuredJob');
        expect(unitLabels($last))->toBe(['job.work', 'job']);
        expect($last['duration_ms'])->toBeInt();
    }
});

it('ships the measures of a queued job that failed', function (): void {
    UnitFailingJob::dispatch()->onConnection('database');

    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 1]);

    $rows = app(LogBufferStore::class)->drain(100);
    $amended = array_values(array_filter($rows, fn (array $row): bool => in_array('job', unitLabels($row), true)));

    expect($amended)->not->toBeEmpty();
    expect(unitLabels(end($amended)))->toBe(['job.work', 'job']);
    expect(end($amended)['duration_ms'])->toBeInt();
});

it('records a sync job into the request and flushes only with the request', function (): void {
    unitRequest(function (): void {
        unitLog('before');
        Measure::track('request.before', fn () => null);
        dispatch_sync(new UnitMeasuredJob);

        expect(unitFlushed())->toBe(0);

        unitLog('after');
        Measure::track('request.after', fn () => null);
    });

    $rows = flushedRows();
    $last = end($rows);

    expect($last['message'])->toBe('after');
    expect($last['origin'])->toBe('http');
    expect($last['span_id'])->toBe($rows[0]['span_id']);
    expect(unitLabels($last))->toBe(['request.before', 'job.work', 'job', 'request.after', 'request']);
    expect(array_column($rows, 'message'))->not->toContain('owlogs.measures');
});

it('keeps the request measures when a sync job fails inside it', function (): void {
    unitRequest(function (): void {
        Measure::track('request.before', fn () => null);

        try {
            dispatch_sync(new UnitFailingJob);
        } catch (RuntimeException) {
            unitLog('caught');
        }
    });

    $rows = flushedRows();
    $last = end($rows);

    expect($last['message'])->toBe('caught');
    expect($last['origin'])->toBe('http');
    expect(unitLabels($last))->toBe(['request.before', 'job.work', 'job', 'request']);
});

it('records an artisan command into the request that called it', function (): void {
    Artisan::command('units:nested', function (): void {
        Measure::track('command.work', fn () => null);
    });

    unitRequest(function (): void {
        unitLog('before');
        Artisan::call('units:nested');

        expect(unitFlushed())->toBe(0);

        unitLog('after');
    });

    $rows = flushedRows();

    expect(unitLabels(end($rows)))->toBe(['command.work', 'command', 'request']);
    expect(end($rows)['origin'])->toBe('http');
});

it('flushes each queued job even while a worker command is running', function (): void {
    UnitMeasuredJob::dispatch()->onConnection('database');

    // What horizon:work looks like: a command around the jobs it pops.
    Artisan::command('units:worker', function (): void {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0]);

        $rows = app(LogBufferStore::class)->drain(100);
        expect(unitLabels(end($rows)))->toBe(['job.work', 'job']);
    });

    Artisan::call('units:worker');
});

it('records a command that threw inside a request without losing the request measures', function (): void {
    Artisan::command('units:broken', function (): void {
        throw new RuntimeException('broken');
    });

    unitRequest(function (): void {
        try {
            Artisan::call('units:broken');
        } catch (RuntimeException) {
            unitLog('caught');
        }

        dispatch_sync(new UnitMeasuredJob);
        expect(unitFlushed())->toBe(0);
    });

    $rows = flushedRows();

    // Whether a thrown command records its own measure depends on the Laravel
    // version (CommandFinished); the rest does not.
    expect(array_values(array_diff(unitLabels(end($rows)), ['command'])))->toBe(['job.work', 'job', 'request']);
});

it('records a sync job into the command that ran it', function (): void {
    Artisan::command('units:dispatch', function (): void {
        dispatch_sync(new UnitMeasuredJob);
        unitLog('after job');
    });

    Artisan::call('units:dispatch');
    $rows = flushedRows();

    expect(unitLabels(end($rows)))->toBe(['job.work', 'job', 'command']);
    expect(end($rows)['origin'])->toBe('cli');
});

it('amends only the trace that ends when several are buffered', function (): void {
    unitRequest(function (): void {
        unitLog('request one');
        Measure::track('one', fn () => null);
    });
    unitRequest(function (): void {
        Measure::track('two', fn () => null);
    });

    $rows = flushedRows();

    expect(array_column($rows, 'message'))->toBe(['request one', 'owlogs.measures']);
    expect(unitLabels($rows[0]))->toBe(['one', 'request']);
    expect(unitLabels($rows[1]))->toBe(['two', 'request']);
    expect($rows[1]['trace_id'])->not->toBe($rows[0]['trace_id']);
});

it('emits one owlogs.measures row when the user measured and nothing is left to amend', function (): void {
    unitRequest(function (): void {
        Measure::track('silent.work', fn () => null);
    });

    $rows = flushedRows();

    expect($rows)->toHaveCount(1);
    expect($rows[0]['message'])->toBe('owlogs.measures');
    expect($rows[0]['level_name'])->toBe('INFO');
    expect(unitLabels($rows[0]))->toBe(['silent.work', 'request']);
    expect($rows[0]['duration_ms'])->toBeInt();
});

it('emits it too when the rows of the trace were flushed mid-request', function (): void {
    config(['owlogs.transport.batch_size' => 1]);
    app('log')->forgetChannel('owlogs');

    unitRequest(function (): void {
        unitLog('one');
        unitLog('two'); // the hard ceiling (2 x batch_size) flushes here
        Measure::checkpoint('late');
    });

    $rows = flushedRows();

    expect(array_column($rows, 'message'))->toBe(['one', 'two', 'owlogs.measures']);
    expect(unitLabels($rows[2]))->toBe(['late', 'request']);
});

it('emits nothing for a silent request without user measures', function (): void {
    unitRequest(function (): void {});

    expect(flushedRows())->toBe([]);
});

it('keeps a collapsed row right when amending it', function (): void {
    unitRequest(function (): void {
        foreach ([1, 2] as $i) {
            unitLog('same line');
        }
        Measure::track('after', fn () => null);
    });

    $rows = flushedRows();

    expect($rows)->toHaveCount(1);
    expect($rows[0]['count'])->toBe(2);
    expect(unitLabels($rows[0]))->toBe(['after', 'request']);
});

/** Only warnings reach the channel: the job auto-logs (info) stay silent. */
function unitWarningsOnly(): void
{
    config(['logging.channels.owlogs.level' => 'warning']);
    app('log')->forgetChannel('owlogs');
}

it('leaves the rows of an earlier unit of the same trace alone', function (bool $traced): void {
    config(['owlogs.fields.trace_id' => $traced]);
    unitWarningsOnly();

    unitRequest(function (): void {
        Log::channel('owlogs')->warning('request row');
        Measure::track('one', fn () => null);
    });
    dispatch_sync(new UnitSilentJob);

    $rows = flushedRows();

    expect(array_column($rows, 'message'))->toBe(['request row']);
    expect(unitLabels($rows[0]))->toBe(['one', 'request']);
})->with(['traced' => true, 'without trace_id' => false]);

it('amends the last row when rows carry no trace_id', function (): void {
    config(['owlogs.fields.trace_id' => false]);

    unitRequest(function (): void {
        unitLog('last');
        Measure::track('after', fn () => null);
    });

    $rows = flushedRows();

    expect(array_column($rows, 'message'))->toBe(['last']);
    expect($rows[0]['trace_id'])->toBeNull();
    expect(unitLabels($rows[0]))->toBe(['after', 'request']);
});

it('caps the measures of a row and keeps the measure of the unit', function (): void {
    Artisan::command('units:daemon', function (): void {
        for ($i = 0; $i < 400; $i++) {
            Measure::checkpoint('step', ['i' => $i, 'pad' => str_repeat('é', 50)]);
        }
        unitLog('mid');
        unitLog('last');
    });

    Artisan::call('units:daemon');
    $rows = flushedRows();

    foreach ($rows as $row) {
        expect(strlen($row['measures']))->toBeLessThanOrEqual(30000)->toBeGreaterThan(29000);
        expect(unitLabels($row)[0])->toBe('step');
    }

    expect(unitLabels($rows[1]))->toContain('command');
    expect(array_slice(unitLabels($rows[1]), -1))->toBe(['command']);
});

it('drops the meta of a last measure too large to ship', function (): void {
    unitRequest(function (): void {
        Measure::checkpoint('huge', ['pad' => str_repeat('x', 40000)]);
        unitLog('mid');
    });

    $rows = flushedRows();

    expect(unitLabels($rows[0]))->toBe(['request']);
});

it('flushes a long command at a nested boundary once its oldest row is old', function (): void {
    Artisan::command('units:daemon', function (): void {
        unitLog('first');
        dispatch_sync(new UnitSilentJob);
        expect(unitFlushed())->toBe(0);

        usleep(2_050_000);
        dispatch_sync(new UnitSilentJob);
        expect(unitFlushed())->toBeGreaterThan(0);
    });

    Artisan::call('units:daemon');
});

it('flushes a long command at a nested boundary once the batch is full', function (string $nested): void {
    config(['owlogs.transport.batch_size' => 10]);

    Artisan::command('units:message', function (): void {});
    Artisan::command('units:daemon', function () use ($nested): void {
        $run = fn () => $nested === 'job' ? dispatch_sync(new UnitSilentJob) : Artisan::call('units:message');

        $run();
        expect(unitFlushed())->toBe(0);

        unitFillBatch();
        $run();
        expect(unitFlushed())->toBeGreaterThanOrEqual(10);
    });

    Artisan::call('units:daemon');
})->with(['job', 'command']);

it('does not flush a request at a nested boundary, even with a full batch', function (): void {
    config(['owlogs.transport.batch_size' => 10]);

    Artisan::command('units:message', function (): void {
        unitFillBatch();
        dispatch_sync(new UnitSilentJob);
    });

    unitRequest(function (): void {
        Artisan::call('units:message');

        expect(unitFlushed())->toBe(0);
    });
});

it('does not flush a queued job at a nested boundary, even under a worker command', function (): void {
    config(['owlogs.transport.batch_size' => 10]);
    UnitDispatchingJob::dispatch()->onConnection('database');

    Artisan::command('units:worker', function (): void {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0]);
    });

    Artisan::call('units:worker');

    // The expectation inside the job would have failed it.
    expect(array_column(app(LogBufferStore::class)->drain(100), 'message'))
        ->toContain('job.completed: UnitDispatchingJob');
});
