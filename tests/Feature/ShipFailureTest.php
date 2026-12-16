<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Skeylup\OwlogsAgent\Jobs\ShipBufferedLogsJob;
use Skeylup\OwlogsAgent\Transport\IngestCircuit;
use Skeylup\OwlogsAgent\Transport\InMemoryLogBufferStore;
use Skeylup\OwlogsAgent\Transport\LogBufferStore;

beforeEach(function (): void {
    $this->store = new InMemoryLogBufferStore;
    $this->app->instance(LogBufferStore::class, $this->store);

    config([
        'owlogs.api_key' => 'test-key',
        'owlogs.transport.ingest_url' => 'https://owlogs.test/api/owlogs/ingest',
    ]);
});

/** A queued job double recording what the ship job asks from the queue. */
function queuedShipJob(int $attempts): array
{
    $calls = (object) ['released' => [], 'failed' => []];
    $queued = Mockery::mock(Job::class);
    $queued->shouldReceive('attempts')->andReturn($attempts);
    $queued->shouldReceive('release')->andReturnUsing(function ($delay = 0) use ($calls): void {
        $calls->released[] = $delay;
    });
    $queued->shouldReceive('fail')->andReturnUsing(function ($e = null) use ($calls): void {
        $calls->failed[] = $e?->getMessage();
    });
    $queued->shouldIgnoreMissing();

    $job = new ShipBufferedLogsJob;
    $job->setJob($queued);

    return [$job, $calls];
}

/** Rows large enough to be sent one per request. */
function oneRowPerChunk(InMemoryLogBufferStore $store, int $rows): void
{
    config(['owlogs.transport.max_payload_bytes' => 10]);
    $store->append(array_map(fn (int $n): array => ['message' => "row {$n}"], range(1, $rows)));
}

it('releases with a growing backoff and requeues the batch while the server is down', function (int $attempt, int $delay): void {
    Http::fake(fn () => throw new ConnectionException('Connection refused'));
    $this->store->append([['message' => 'a'], ['message' => 'b']]);
    [$job, $calls] = queuedShipJob($attempt);

    $job->handle($this->store);

    expect($calls->released)->toBe([$delay])
        ->and($calls->failed)->toBe([])
        ->and($this->store->size())->toBe(2)
        ->and(IngestCircuit::isTripped())->toBeFalse();
})->with(['first attempt' => [1, 5], 'second attempt' => [2, 30]]);

it('surfaces the failure on the last attempt and still keeps the rows', function (): void {
    Http::fake(['owlogs.test/*' => Http::response('boom', 500)]);
    $this->store->append([['message' => 'a']]);
    [$job, $calls] = queuedShipJob(3);

    expect(fn () => $job->handle($this->store))->toThrow(RuntimeException::class, 'status 500');

    expect($calls->released)->toBe([])
        ->and($this->store->size())->toBe(1);
});

it('requeues the failing chunk and the ones not sent yet, not the delivered one', function (): void {
    Http::fakeSequence('owlogs.test/*')->push('', 200)->push('', 503);
    oneRowPerChunk($this->store, 3);
    [$job] = queuedShipJob(1);

    $job->handle($this->store);

    expect(array_column($this->store->drain(10), 'message'))->toBe(['row 2', 'row 3']);
    Http::assertSentCount(2);
});

it('fails without retrying nor tripping the circuit on a rejected payload', function (int $status): void {
    Http::fake(['owlogs.test/*' => Http::response('rejected', $status)]);
    $this->store->append([['message' => 'a']]);
    [$job, $calls] = queuedShipJob(1);

    $job->handle($this->store);

    expect($calls->failed)->toBe(["Owlogs ingestion rejected with status {$status}: rejected"])
        ->and($calls->released)->toBe([])
        ->and($this->store->size())->toBe(0)
        ->and(IngestCircuit::isTripped())->toBeFalse();
})->with([401, 413, 422]);

it('stops posting once the quota is exhausted and keeps everything unsent', function (): void {
    Http::fake(['owlogs.test/*' => Http::response('quota', 429)]);
    oneRowPerChunk($this->store, 3);

    (new ShipBufferedLogsJob)->handle($this->store);

    expect($this->store->size())->toBe(3);
    Http::assertSentCount(1);
});

it('does not loop on 429 when the circuit breaker is disabled', function (): void {
    config(['owlogs.transport.circuit.enabled' => false]);
    Bus::fake();
    Http::fake(['owlogs.test/*' => Http::response('quota', 429)]);
    oneRowPerChunk($this->store, 2);

    (new ShipBufferedLogsJob)->handle($this->store);

    // The rows wait for the next flush instead of an immediate follow-up job.
    Bus::assertNotDispatched(ShipBufferedLogsJob::class);
    Http::assertSentCount(1);
    expect($this->store->size())->toBe(2);
});

it('sends plain JSON when compression is off', function (): void {
    config(['owlogs.transport.compression' => false]);
    Http::fake();
    $this->store->append([['message' => 'plain']]);

    (new ShipBufferedLogsJob)->handle($this->store);

    Http::assertSent(fn ($request): bool => $request->body() === '{"logs":[{"message":"plain"}]}'
        && ! $request->hasHeader('Content-Encoding'));
});

it('delivers rows holding invalid UTF-8 instead of losing the whole batch', function (): void {
    config(['owlogs.transport.compression' => false]);
    Http::fake();
    $this->store->append([['message' => "binary \xB1\x31"], ['message' => 'fine']]);

    (new ShipBufferedLogsJob)->handle($this->store);

    Http::assertSent(fn ($request): bool => count(json_decode($request->body(), true)['logs']) === 2);
});

it('judges collapsed rows on their last occurrence and keeps rows without a usable date', function (): void {
    config(['owlogs.transport.buffer.max_age_s' => 60, 'owlogs.transport.compression' => false]);
    Http::fake();
    $old = gmdate('Y-m-d H:i:s.000', time() - 3600);
    $now = gmdate('Y-m-d H:i:s.000');
    $this->store->append([
        ['message' => 'old', 'logged_at' => $old],
        ['message' => 'still active', 'logged_at' => $old, 'last_at' => $now],
        ['message' => 'no date'],
        ['message' => 'odd date', 'logged_at' => 'yesterday'],
    ]);

    (new ShipBufferedLogsJob)->handle($this->store);

    Http::assertSent(function ($request): bool {
        $messages = array_column(json_decode($request->body(), true)['logs'], 'message');

        return array_slice($messages, 1) === ['still active', 'no date', 'odd date']
            && str_starts_with($messages[0], 'owlogs.agent.dropped_rows: 1 ');
    });
});

it('arms a follow-up when nothing was drained but rows remain', function (): void {
    Bus::fake();
    $store = Mockery::mock(LogBufferStore::class);
    $store->shouldReceive('drain')->andReturn([]);
    $store->shouldReceive('size')->andReturn(5);

    (new ShipBufferedLogsJob)->handle($store);

    Bus::assertDispatchedTimes(ShipBufferedLogsJob::class, 1);
});

it('survives a Cache outage while arming the follow-up', function (): void {
    Bus::fake();
    Cache::shouldReceive('forget', 'has', 'pull')->andReturn(false);
    Cache::shouldReceive('add')->andThrow(new RuntimeException('cache down'));
    $store = Mockery::mock(LogBufferStore::class);
    $store->shouldReceive('drain')->andReturn([]);
    $store->shouldReceive('size')->andReturn(1);

    (new ShipBufferedLogsJob)->handle($store);

    Bus::assertDispatched(ShipBufferedLogsJob::class);
});

it('keeps quiet when the store cannot take the rows back', function (): void {
    Http::fake(['owlogs.test/*' => Http::response('quota', 429)]);
    $store = Mockery::mock(LogBufferStore::class);
    $store->shouldReceive('drain')->andReturn([['message' => 'a']]);
    $store->shouldReceive('append')->once()->andThrow(new RuntimeException('disk full'));
    $store->shouldReceive('size')->andReturn(0);

    (new ShipBufferedLogsJob)->handle($store);

    expect(IngestCircuit::isTripped())->toBeTrue();
});

it('runs on the configured queue and connection', function (): void {
    config(['owlogs.transport.queue' => 'logs', 'owlogs.transport.connection' => 'redis']);

    $job = new ShipBufferedLogsJob;

    expect($job->queue)->toBe('logs')->and($job->connection)->toBe('redis');
});

it('reports a permanent failure on the local channel only', function (): void {
    $single = Mockery::mock();
    $single->shouldReceive('warning')->once()
        ->with('Owlogs ShipBufferedLogsJob failed permanently', ['error' => 'gave up']);
    Log::shouldReceive('channel')->with('single')->andReturn($single);

    (new ShipBufferedLogsJob)->failed(new RuntimeException('gave up'));
});
