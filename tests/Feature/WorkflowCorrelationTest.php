<?php

declare(strict_types=1);

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Skeylup\OwlogsAgent\Jobs\ShipBufferedLogsJob;
use Skeylup\OwlogsAgent\Tests\Support\Context;
use Skeylup\OwlogsAgent\Transport\LogBufferStore;

/*
 * A workflow is everything one entry point causes: the request (or command),
 * the events it fires, the jobs it dispatches (sync or queued) and theirs.
 * Every row of it carries the same trace_id; each execution has its own
 * span_id and points at its dispatcher with parent_span_id.
 */

// Artisan::call() in a test only fires the console events with this trait.
if (trait_exists(WithConsoleEvents::class)) {
    uses(WithConsoleEvents::class);
}

function workflowLog(string $message): void
{
    Log::channel('owlogs')->info($message);
}

final class WorkflowOrderPlaced {}

final class WorkflowSyncJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(): void
    {
        workflowLog('inside sync job');
    }
}

final class WorkflowFailingSyncJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(): void
    {
        workflowLog('inside failing sync job');

        throw new RuntimeException('boom');
    }
}

final class WorkflowQueuedJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(): void
    {
        workflowLog('inside queued job');
        WorkflowNestedJob::dispatch()->onConnection('database');
        workflowLog('after nested dispatch');
    }
}

final class WorkflowNestedJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(): void
    {
        workflowLog('inside nested job');
    }
}

final class WorkflowRetriedJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 2;

    public function handle(): void
    {
        workflowLog('attempt '.$this->attempts());

        if ($this->attempts() === 1) {
            $this->release();
        }
    }
}

final class WorkflowSelfFailingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(): void
    {
        $this->fail(new RuntimeException('gave up'));

        workflowLog('cleaning up after fail');
    }
}

beforeEach(function (): void {
    Bus::fake([ShipBufferedLogsJob::class]);
    Context::flush();

    config([
        // Not every Testbench version defaults to an in-memory database.
        'database.default' => 'workflow',
        'database.connections.workflow' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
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

/** Runs the queued jobs one by one, as a worker would. */
function workQueue(int $jobs): void
{
    for ($i = 0; $i < $jobs; $i++) {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0]);
    }
}

/**
 * Every buffered row, keyed by its message.
 *
 * @return array<string, array<string, mixed>>
 */
function workflowRows(): array
{
    app()->terminate();

    $rows = [];

    foreach (app(LogBufferStore::class)->drain(500) as $row) {
        $rows[(string) $row['message']] = $row;
    }

    return $rows;
}

it('keeps one trace from the request to its events, sync jobs, queued jobs and nested jobs', function (): void {
    Event::listen(WorkflowOrderPlaced::class, fn () => workflowLog('inside listener'));

    Route::post('/orders', function () {
        workflowLog('before');
        event(new WorkflowOrderPlaced);
        dispatch_sync(new WorkflowSyncJob);
        workflowLog('after sync job');
        WorkflowQueuedJob::dispatch()->onConnection('database');
        workflowLog('end of request');

        return 'ok';
    });

    $response = $this->post('/orders')->assertOk();
    workQueue(2);
    $rows = workflowRows();

    $request = $rows['before'];
    expect(array_unique(array_column($rows, 'trace_id')))->toBe([$response->headers->get('X-Trace-Id')]);

    foreach (['before', 'inside listener', 'after sync job', 'end of request', 'job.dispatched: WorkflowQueuedJob'] as $message) {
        expect($rows[$message])->toMatchArray([
            'span_id' => $request['span_id'],
            'parent_span_id' => null,
            'origin' => 'http',
            'job_class' => null,
        ]);
    }

    $sync = $rows['inside sync job'];
    $queued = $rows['inside queued job'];
    $nested = $rows['inside nested job'];

    expect($sync)->toMatchArray(['origin' => 'queue', 'job_class' => WorkflowSyncJob::class, 'parent_span_id' => $request['span_id']]);
    expect($queued)->toMatchArray(['origin' => 'queue', 'job_class' => WorkflowQueuedJob::class, 'parent_span_id' => $request['span_id']]);
    expect($nested)->toMatchArray(['origin' => 'queue', 'job_class' => WorkflowNestedJob::class, 'parent_span_id' => $queued['span_id']]);
    expect($rows['after nested dispatch']['span_id'])->toBe($queued['span_id']);
    expect($rows['job.dispatched: WorkflowNestedJob']['span_id'])->toBe($queued['span_id']);
    expect($rows['job.completed: WorkflowSyncJob']['span_id'])->toBe($sync['span_id']);
    expect(array_unique([$request['span_id'], $sync['span_id'], $queued['span_id'], $nested['span_id']]))->toHaveCount(4);
});

it('gives the request its context back after a sync job fails', function (): void {
    Route::get('/checkout', function () {
        workflowLog('before');

        try {
            dispatch_sync(new WorkflowFailingSyncJob);
        } catch (RuntimeException) {
            workflowLog('after failure');
        }

        return 'ok';
    });

    $this->get('/checkout')->assertOk();
    $rows = workflowRows();

    $job = $rows['inside failing sync job'];
    expect($rows['job.failed: WorkflowFailingSyncJob — boom'])->toMatchArray([
        'span_id' => $job['span_id'],
        'trace_id' => $rows['before']['trace_id'],
    ]);
    expect($rows['after failure'])->toMatchArray([
        'trace_id' => $rows['before']['trace_id'],
        'span_id' => $rows['before']['span_id'],
        'origin' => 'http',
        'job_class' => null,
    ]);
});

it('keeps the trace and the dispatcher across retries, with a span per attempt', function (): void {
    Route::get('/retry', function () {
        workflowLog('before');
        WorkflowRetriedJob::dispatch()->onConnection('database');

        return 'ok';
    });

    $this->get('/retry')->assertOk();
    workQueue(2);
    $rows = workflowRows();

    foreach (['attempt 1', 'attempt 2'] as $message) {
        expect($rows[$message])->toMatchArray([
            'trace_id' => $rows['before']['trace_id'],
            'parent_span_id' => $rows['before']['span_id'],
        ]);
    }

    expect($rows['attempt 1']['span_id'])->not->toBe($rows['attempt 2']['span_id']);
});

it('gives the request its context back after it calls an artisan command', function (): void {
    Artisan::command('workflow:sync-stock', function (): void {
        workflowLog('inside command');
    });

    Route::get('/stock', function () {
        workflowLog('before');
        Artisan::call('workflow:sync-stock');
        workflowLog('after command');

        return 'ok';
    });

    $this->get('/stock')->assertOk();
    $rows = workflowRows();

    expect($rows['inside command']['trace_id'])->toBe($rows['before']['trace_id']);
    expect($rows['after command'])->toMatchArray([
        'trace_id' => $rows['before']['trace_id'],
        'span_id' => $rows['before']['span_id'],
        'origin' => 'http',
    ]);
});

it('starts a new trace for each command run by the same process', function (): void {
    Artisan::command('workflow:first', function (): void {
        workflowLog('first command');
        WorkflowQueuedJob::dispatch()->onConnection('database');
    });
    Artisan::command('workflow:second', function (): void {
        workflowLog('second command');
    });

    Artisan::call('workflow:first');
    Artisan::call('workflow:second');
    workQueue(2);
    $rows = workflowRows();

    expect($rows['second command']['trace_id'])->not->toBe($rows['first command']['trace_id']);

    foreach (['inside queued job', 'inside nested job'] as $message) {
        expect($rows[$message]['trace_id'])->toBe($rows['first command']['trace_id']);
    }

    expect($rows['inside queued job']['parent_span_id'])->toBe($rows['first command']['span_id']);
});

it('keeps the same line of two executions as two rows', function (): void {
    Route::get('/twice', function () {
        dispatch_sync(new WorkflowSyncJob);
        dispatch_sync(new WorkflowSyncJob);

        return 'ok';
    });

    $this->get('/twice')->assertOk();
    app()->terminate();

    $rows = array_values(array_filter(
        app(LogBufferStore::class)->drain(500),
        fn (array $row): bool => $row['message'] === 'inside sync job',
    ));

    expect($rows)->toHaveCount(2);
    expect($rows[0]['span_id'])->not->toBe($rows[1]['span_id']);
});

it('keeps the job context after it fails itself, and restores the caller once it returns', function (): void {
    Route::get('/self-failing', function () {
        workflowLog('before');
        dispatch_sync(new WorkflowSelfFailingJob);
        workflowLog('after self failure');

        return 'ok';
    });

    $this->get('/self-failing')->assertOk();
    $rows = workflowRows();

    expect($rows['cleaning up after fail'])->toMatchArray(['origin' => 'queue', 'job_class' => WorkflowSelfFailingJob::class]);
    expect($rows['cleaning up after fail']['span_id'])->not->toBe($rows['before']['span_id']);
    expect($rows['after self failure'])->toMatchArray(['origin' => 'http', 'span_id' => $rows['before']['span_id']]);
});

it('restores the caller of a command whose own nested command threw', function (): void {
    Artisan::command('workflow:broken', function (): void {
        throw new RuntimeException('broken');
    });
    Artisan::command('workflow:outer', function (): void {
        try {
            Artisan::call('workflow:broken');
        } catch (RuntimeException) {
            workflowLog('caught');
        }
    });

    Route::get('/outer', function () {
        workflowLog('before');
        Artisan::call('workflow:outer');
        workflowLog('after outer command');

        return 'ok';
    });

    $this->get('/outer')->assertOk();
    $rows = workflowRows();

    expect($rows['after outer command'])->toMatchArray([
        'origin' => 'http',
        'trace_id' => $rows['before']['trace_id'],
        'span_id' => $rows['before']['span_id'],
    ]);
});
