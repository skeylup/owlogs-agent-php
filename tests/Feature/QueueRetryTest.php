<?php

declare(strict_types=1);

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Events\JobRetryRequested;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Skeylup\OwlogsAgent\AutoLogger;
use Skeylup\OwlogsAgent\Jobs\ShipBufferedLogsJob;
use Skeylup\OwlogsAgent\Tests\Support\Context;

/*
 * queue:retry fires JobRetryRequested with a raw failed_jobs row (stdClass),
 * not a Job. owlogs-agent 1.0.24 called resolveName() on it, so the command
 * stopped and the job stayed in failed_jobs.
 */
class QueueRetryInvoiceJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function handle(): void {}
}

beforeEach(function (): void {
    Bus::fake([ShipBufferedLogsJob::class]);
    Context::flush();

    config([
        'database.default' => 'retry',
        'database.connections.retry' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'queue.default' => 'database',
        'queue.connections.database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90],
        'queue.failed' => ['driver' => 'database-uuids', 'database' => 'retry', 'table' => 'failed_jobs'],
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
    Schema::create('failed_jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('uuid')->unique();
        $table->text('connection');
        $table->text('queue');
        $table->longText('payload');
        $table->longText('exception');
        $table->timestamp('failed_at')->useCurrent();
    });

    // The failer is a singleton: rebuild it on this test's database.
    app()->forgetInstance('queue.failer');
    Event::forget(JobRetryRequested::class);
    config(['owlogs.auto_log' => ['job_retrying' => true]]);
    (new AutoLogger)->register();
});

/** Puts a failed job in failed_jobs, as the worker would, and returns its uuid. */
function failJob(array $payloadOverrides = []): string
{
    $uuid = (string) Str::uuid();
    $payload = array_replace_recursive([
        'uuid' => $uuid,
        'displayName' => QueueRetryInvoiceJob::class,
        'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
        'maxTries' => null,
        'maxExceptions' => null,
        'timeout' => null,
        'retryUntil' => null,
        'data' => [
            'commandName' => QueueRetryInvoiceJob::class,
            'command' => serialize(new QueueRetryInvoiceJob),
        ],
        'attempts' => 1,
    ], $payloadOverrides);

    DB::table('failed_jobs')->insert([
        'uuid' => $uuid,
        'connection' => 'database',
        'queue' => 'default',
        'payload' => json_encode($payload),
        'exception' => 'RuntimeException: nope',
        'failed_at' => now(),
    ]);

    return $uuid;
}

/** @return array<int, array<string, mixed>> */
function retryingRows(): array
{
    return flushedRows('job.retrying');
}

it('puts the job back on its queue and logs job.retrying', function (): void {
    $uuid = failJob();

    $exit = Artisan::call('queue:retry', ['id' => [$uuid]]);

    expect($exit)->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(1);

    $rows = retryingRows();
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['message'])->toBe('job.retrying: QueueRetryInvoiceJob');
    $context = is_string($rows[0]['context'] ?? null) ? json_decode($rows[0]['context'], true) : ($rows[0]['context'] ?? []);
    expect($context)->toMatchArray([
        'job' => QueueRetryInvoiceJob::class,
        'uuid' => $uuid,
        'queue' => 'default',
        'connection' => 'database',
    ]);
})->skip(! class_exists(JobRetryRequested::class), 'no JobRetryRequested on this Laravel');

it('names the real class when the job has a custom display name', function (): void {
    $uuid = failJob(['displayName' => 'Send the invoice']);

    Artisan::call('queue:retry', ['id' => [$uuid]]);

    expect(array_column(retryingRows(), 'message'))->toBe(['job.retrying: QueueRetryInvoiceJob']);
})->skip(! class_exists(JobRetryRequested::class), 'no JobRetryRequested on this Laravel');

it('never lets a failing listener stop the code that fired the event', function (): void {
    $row = new class
    {
        public function __isset(string $name): bool
        {
            throw new RuntimeException('unreadable row');
        }
    };

    $log = tempnam(sys_get_temp_dir(), 'owlogs-error-log');
    $previous = ini_set('error_log', $log);

    try {
        expect(fn () => event(new JobRetryRequested($row)))->not->toThrow(Throwable::class)
            ->and(retryingRows())->toBe([])
            ->and((string) file_get_contents($log))->toContain('JobRetryRequested listener failed: RuntimeException: unreadable row');
    } finally {
        ini_set('error_log', (string) $previous);
        @unlink($log);
    }
})->skip(! class_exists(JobRetryRequested::class), 'no JobRetryRequested on this Laravel');
