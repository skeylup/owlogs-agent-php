<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Skeylup\OwlogsAgent\Jobs\ShipBufferedLogsJob;
use Skeylup\OwlogsAgent\Transport\IngestCircuit;
use Skeylup\OwlogsAgent\Transport\InMemoryLogBufferStore;
use Skeylup\OwlogsAgent\Transport\LogBufferStore;

beforeEach(function (): void {
    IngestCircuit::reset();

    $this->store = new InMemoryLogBufferStore;
    $this->app->instance(LogBufferStore::class, $this->store);

    config([
        'owlogs.api_key' => 'test-key',
        'owlogs.transport.compression' => false,
        'owlogs.transport.ship.batch_count' => 10,
        'owlogs.transport.max_payload_bytes' => 512 * 1024,
        'owlogs.transport.circuit.enabled' => true,
        'owlogs.transport.circuit.cooldown_s' => 300,
        'owlogs.transport.buffer.max_age_s' => 0,
    ]);
});

afterEach(function (): void {
    IngestCircuit::reset();
});

/**
 * @return list<array<string, mixed>>
 */
function bufferedRows(int $count): array
{
    $rows = [];
    for ($index = 0; $index < $count; $index++) {
        $rows[] = ['message' => "row {$index}", 'logged_at' => gmdate('Y-m-d H:i:s.0')];
    }

    return $rows;
}

/**
 * A ship job on a queued job double that records its releases
 * (`withFakeQueueInteractions` only exists from Laravel 11).
 *
 * @return array{0: ShipBufferedLogsJob, 1: object{delays: list<int>}}
 */
function releasedShipJob(): array
{
    $released = (object) ['delays' => []];
    $queued = Mockery::mock(Job::class);
    $queued->shouldReceive('attempts')->andReturn(1);
    $queued->shouldReceive('release')->andReturnUsing(function ($delay = 0) use ($released): void {
        $released->delays[] = $delay;
    });
    $queued->shouldIgnoreMissing();

    $job = new ShipBufferedLogsJob;
    $job->setJob($queued);

    return [$job, $released];
}

/**
 * @return list<int>
 */
function sentBatchSizes(): array
{
    return Http::recorded()
        ->map(fn (array $pair): int => count(json_decode($pair[0]->body(), true)['logs'] ?? []))
        ->values()
        ->all();
}

it('sends a batch the server finds too large again in halves', function (): void {
    Http::fakeSequence()
        ->push('too large', 413)
        ->push(['accepted' => 2, 'buffered' => 2], 202)
        ->push(['accepted' => 2, 'buffered' => 2], 202);

    $this->store->append(bufferedRows(4));

    (new ShipBufferedLogsJob)->handle($this->store);

    expect(sentBatchSizes())->toBe([4, 2, 2]);
    expect($this->store->size())->toBe(0);
    expect(IngestCircuit::isTripped())->toBeFalse();
});

it('drops a single row still too large instead of looping', function (): void {
    Http::fake(['*' => Http::response('too large', 413)]);

    $this->store->append(bufferedRows(1));

    (new ShipBufferedLogsJob)->handle($this->store);

    Http::assertSentCount(1);
    expect($this->store->size())->toBe(0);
});

it('re-arms after the Retry-After of a rate limit, not the whole cooldown', function (): void {
    Http::fake(['*' => Http::response(
        ['error' => 'volume_rate_limit', 'message' => 'slow down'],
        429,
        ['Retry-After' => '60'],
    )]);

    $this->store->append(bufferedRows(2));

    (new ShipBufferedLogsJob)->handle($this->store);

    expect(IngestCircuit::isTripped())->toBeTrue();
    expect(IngestCircuit::state()['reason'])->toBe('volume_rate_limit');
    expect($this->store->size())->toBe(2);

    $this->travel(61)->seconds();

    expect(IngestCircuit::isTripped())->toBeFalse();
});

it('never trips longer than the configured cooldown whatever Retry-After says', function (): void {
    config(['owlogs.transport.circuit.cooldown_s' => 30]);
    Http::fake(['*' => Http::response(['error' => 'volume_rate_limit'], 429, ['Retry-After' => '86400'])]);

    $this->store->append(bufferedRows(1));

    (new ShipBufferedLogsJob)->handle($this->store);

    $this->travel(31)->seconds();

    expect(IngestCircuit::isTripped())->toBeFalse();
});

it('retries a 503 after its Retry-After delay', function (): void {
    Http::fake(['*' => Http::response(['error' => 'back_pressure'], 503, ['Retry-After' => '7'])]);

    $this->store->append(bufferedRows(1));

    [$job, $released] = releasedShipJob();
    $job->handle($this->store);

    expect($released->delays)->toBe([7]);
    expect($this->store->size())->toBe(1);
    expect(IngestCircuit::isTripped())->toBeFalse();
});

it('reads Retry-After given as an HTTP date', function (): void {
    $at = gmdate('D, d M Y H:i:s', time() + 20).' GMT';
    Http::fake(['*' => Http::response('busy', 503, ['Retry-After' => $at])]);

    $this->store->append(bufferedRows(1));

    [$job, $released] = releasedShipJob();
    $job->handle($this->store);

    expect($released->delays)->toHaveCount(1)
        ->and($released->delays[0])->toBeGreaterThanOrEqual(18)->toBeLessThanOrEqual(20);
});

it('keeps the default backoff when a 5xx has no Retry-After', function (): void {
    Http::fake(['*' => Http::response('boom', 502)]);

    $this->store->append(bufferedRows(1));

    [$job, $released] = releasedShipJob();
    $job->handle($this->store);

    expect($released->delays)->toBe([5]);
});

it('notes in the local log the rows the server set aside', function (): void {
    Http::fake(['*' => Http::response([
        'accepted' => 1,
        'buffered' => 1,
        'rejected' => [['index' => 1, 'field' => 'logged_at', 'reason' => 'invalid timestamp']],
    ], 202)]);
    Log::spy();

    $this->store->append(bufferedRows(2));

    (new ShipBufferedLogsJob)->handle($this->store);

    expect($this->store->size())->toBe(0);
    Log::shouldHaveReceived('channel')->with('single');
    Http::assertSent(fn (Request $request): bool => count(json_decode($request->body(), true)['logs']) === 2);
});

it('names each batch after its rows so a resent batch keeps its id', function (): void {
    Http::fake(['*' => Http::response(['accepted' => 2, 'buffered' => 2], 202)]);
    $rows = bufferedRows(2);

    $this->store->append($rows);
    (new ShipBufferedLogsJob)->handle($this->store);
    $this->store->append($rows);
    (new ShipBufferedLogsJob)->handle($this->store);
    $this->store->append(bufferedRows(3));
    (new ShipBufferedLogsJob)->handle($this->store);

    $ids = Http::recorded()->map(fn (array $pair): string => $pair[0]->header('X-Owlogs-Batch-Id')[0] ?? '')->values()->all();

    expect($ids[0])->toMatch('/^[0-9a-f]{64}$/')
        ->and($ids[1])->toBe($ids[0])
        ->and($ids[2])->not->toBe($ids[0]);
});
