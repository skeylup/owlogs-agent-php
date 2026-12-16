<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Skeylup\OwlogsAgent\Transport\IngestCircuit;
use Skeylup\OwlogsAgent\Transport\LogBufferStore;

/*
 * Output is read through Artisan::call so that these also run on Laravel 8,
 * whose PendingCommand cannot match a substring.
 */
beforeEach(function (): void {
    config([
        'owlogs.api_key' => 'test-key-1234',
        'owlogs.transport.ingest_url' => 'https://owlogs.test/api/owlogs/ingest',
    ]);
    $this->envPath = sys_get_temp_dir().'/owlogs-console-'.uniqid().'.env';
    file_put_contents($this->envPath, "APP_NAME=Demo\n");
});

afterEach(function (): void {
    @unlink($this->envPath);
});

/** @return array{0: int, 1: string} */
function runDoctor(): array
{
    $code = Artisan::call('owlogs:doctor', ['--queue-timeout' => 0]);

    return [$code, Artisan::output()];
}

it('explains each answer of the ingest endpoint', function (int $status, string $text, int $code): void {
    Http::fake(['owlogs.test/*' => Http::response('', $status)]);

    [$exit, $output] = runDoctor();

    expect($exit)->toBe($code)->and($output)->toContain($text);
})->with([
    'no subscription' => [403, 'subscription inactive (403)', 1],
    'rate limited' => [429, 'rate limited (429)', 0],
    'server error' => [500, 'unexpected status 500', 1],
]);

it('fails on a disabled agent or an unknown buffer store', function (string $key, mixed $value, string $text): void {
    Http::fake(['owlogs.test/*' => Http::response('', 422)]);
    config([$key => $value]);

    [$exit, $output] = runDoctor();

    expect($exit)->toBe(1)->and($output)->toContain($text);
})->with([
    'disabled' => ['owlogs.enabled', false, 'agent disabled'],
    'unknown store' => ['owlogs.transport.buffer_store', 'sqlite', "unknown buffer_store 'sqlite'"],
    'unknown queue' => ['queue.default', 'nowhere', "queue connection 'nowhere' is not defined"],
]);

it('checks that the file buffer can be written', function (bool $writable): void {
    Http::fake(['owlogs.test/*' => Http::response('', 422)]);
    $blocker = sys_get_temp_dir().'/owlogs-doctor-'.uniqid();
    if (! $writable) {
        file_put_contents($blocker, 'x');
    }
    config([
        'owlogs.transport.buffer_store' => 'file',
        'owlogs.transport.file_path' => $blocker.'/buffer.jsonl',
    ]);

    [$exit, $output] = runDoctor();

    expect($exit)->toBe($writable ? 0 : 1)
        ->and($output)->toContain($writable ? 'is writable' : 'is not writable');

    is_dir($blocker) ? rmdir($blocker) : unlink($blocker);
})->with(['writable' => true, 'blocked' => false]);

it('reports a crashing check as failed and goes on', function (): void {
    Http::fake(['owlogs.test/*' => Http::response('', 422)]);
    $store = Mockery::mock(LogBufferStore::class);
    $store->shouldReceive('size')->andThrow(new RuntimeException('store exploded'));
    app()->instance(LogBufferStore::class, $store);

    [$exit, $output] = runDoctor();

    expect($exit)->toBe(1)->and($output)->toContain('store exploded')->toContain('fail=1');
});

it('reports a Cache that cannot do the debounce round-trip', function (bool $throws): void {
    Http::fake(['owlogs.test/*' => Http::response('', 422)]);
    // Laravel 8 builds its cache commands from the real manager: boot them first.
    Artisan::all();
    $cache = Mockery::mock()->shouldIgnoreMissing();
    $cache->shouldReceive('driver', 'store')->andReturnSelf();
    $add = $cache->shouldReceive('add');
    $throws ? $add->andThrow(new RuntimeException('cache down')) : $add->andReturn(false);
    Cache::swap($cache);

    [$exit, $output] = runDoctor();

    expect($exit)->toBe(1)->and($output)->toContain($throws ? 'Cache::add probe failed' : 'round-trip failed');
})->with(['throws' => true, 'refuses' => false]);

it('notes a disabled circuit breaker', function (): void {
    Http::fake(['owlogs.test/*' => Http::response('', 422)]);
    IngestCircuit::trip(403);
    config(['owlogs.transport.circuit.enabled' => false]);

    expect(runDoctor()[1])->toContain('circuit breaker disabled');
});

it('installs despite an endpoint that cannot confirm the key', function (int $status, string $text): void {
    Http::fake(['owlogs.test/*' => Http::response('', $status)]);

    $exit = Artisan::call('owlogs:install', [
        '--key' => 'sk-live-123',
        '--buffer-store' => 'file',
        '--env-file' => $this->envPath,
        '--skip-doctor' => true,
    ]);

    expect($exit)->toBe(0)
        ->and(Artisan::output())->toContain($text)
        ->and(file_get_contents($this->envPath))->toContain('OWLOGS_API_KEY=sk-live-123');
})->with([
    [403, 'subscription is inactive (403)'],
    [429, 'rate limited the validation ping (429)'],
    [500, 'Unexpected status 500'],
]);

it('fails on a missing env file without creating it', function (): void {
    unlink($this->envPath);

    $exit = Artisan::call('owlogs:install', [
        '--key' => 'sk-live-123',
        '--buffer-store' => 'file',
        '--env-file' => $this->envPath,
        '--no-validate' => true,
    ]);

    expect($exit)->toBe(1)->and(is_file($this->envPath))->toBeFalse();
});

it('quotes values that need it and recognises quoted existing ones', function (): void {
    file_put_contents($this->envPath, "OWLOGS_API_KEY='key with space'\nexport OWLOGS_QUEUE=old\n");
    $install = fn () => Artisan::call('owlogs:install', [
        '--key' => 'key with space',
        '--buffer-store' => 'file',
        '--queue' => 'a "b" queue',
        '--ingest-url' => '  ',
        '--env-file' => $this->envPath,
        '--no-validate' => true,
        '--skip-doctor' => true,
    ]);

    $install();
    expect(Artisan::output())->toContain('unchanged');
    $contents = file_get_contents($this->envPath);

    expect($contents)->toContain("OWLOGS_API_KEY='key with space'")
        ->toContain('OWLOGS_QUEUE="a \"b\" queue"')
        ->not->toContain('OWLOGS_INGEST_URL');

    // A second run reads the quoted value back and rewrites nothing.
    $install();

    expect(file_get_contents($this->envPath))->toBe($contents);
});

it('lists a failing step when emitting test logs without a database', function (): void {
    DB::shouldReceive('select')->andThrow(new RuntimeException('no database'));

    $exit = Artisan::call('owlogs:emit-test-logs', ['--run-id' => 'run-1']);

    expect($exit)->toBe(0)
        ->and(Artisan::output())->toContain('fail: RuntimeException: no database')
        ->toContain('failed=1');
});
