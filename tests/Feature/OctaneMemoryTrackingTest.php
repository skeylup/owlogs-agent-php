<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Skeylup\OwlogsAgent\Listeners\TrackOctaneMemoryDelta;

beforeEach(function (): void {
    TrackOctaneMemoryDelta::resetForTesting();
    config([
        // Low floors: the test does not have to allocate 50 MB.
        'owlogs.octane.leak_signal_threshold_mb' => 1,
        'owlogs.octane.boot_skip_threshold_mb' => 0,
    ]);
});

function octaneEvent(Request $request): object
{
    return new class($request)
    {
        public function __construct(public Request $request) {}
    };
}

function leakLines(): ArrayObject
{
    $lines = new ArrayObject;
    Log::shouldReceive('channel')->with('owlogs')->andReturn(new class($lines)
    {
        public function __construct(private ArrayObject $lines) {}

        public function warning(string $message, array $context): void
        {
            $this->lines[] = [$message, $context];
        }
    });

    return $lines;
}

it('logs a leak signal when the worker keeps memory above the threshold', function (): void {
    $lines = leakLines();
    $listener = new TrackOctaneMemoryDelta;
    $event = octaneEvent(Request::create('/dashboard', 'GET'));

    $listener->whenReceived($event);
    $hog = str_repeat('x', 8 * 1024 * 1024);
    $listener->whenTerminated($event);

    expect(strlen($hog))->toBeGreaterThan(0)
        ->and($lines->getArrayCopy())->toHaveCount(1)
        ->and($lines[0][0])->toStartWith('[octane.req.leak_signal]')
        ->and($lines[0][1]['delta_mb'])->toBeGreaterThanOrEqual(1)
        ->and($lines[0][1]['uri'])->toBe('http://localhost/dashboard')
        ->and($lines[0][1]['method'])->toBe('GET');
});

it('says nothing for a request below the threshold', function (): void {
    config(['owlogs.octane.leak_signal_threshold_mb' => 500]);
    $lines = leakLines();
    $listener = new TrackOctaneMemoryDelta;
    $event = octaneEvent(Request::create('/healthz', 'GET'));

    $listener->whenReceived($event);
    $listener->whenTerminated($event);

    expect($lines->getArrayCopy())->toBe([]);
});

it('skips a worker that has not warmed up yet', function (): void {
    config(['owlogs.octane.boot_skip_threshold_mb' => intdiv(memory_get_usage(true), 1024 * 1024) + 100]);
    $lines = leakLines();
    $listener = new TrackOctaneMemoryDelta;
    $event = octaneEvent(Request::create('/dashboard', 'GET'));

    $listener->whenReceived($event);
    $hog = str_repeat('y', 4 * 1024 * 1024);
    $listener->whenTerminated($event);

    expect(strlen($hog))->toBeGreaterThan(0)->and($lines->getArrayCopy())->toBe([]);
});

it('does nothing when the request start was never seen', function (): void {
    $lines = leakLines();

    (new TrackOctaneMemoryDelta)->whenTerminated(octaneEvent(Request::create('/orphan', 'GET')));

    expect($lines->getArrayCopy())->toBe([]);
});

it('never breaks the worker when logging fails', function (): void {
    Log::shouldReceive('channel')->andThrow(new RuntimeException('log down'));
    $listener = new TrackOctaneMemoryDelta;
    $event = octaneEvent(Request::create('/dashboard', 'GET'));

    $listener->whenReceived($event);
    $hog = str_repeat('z', 4 * 1024 * 1024);
    $listener->whenTerminated($event);

    expect(strlen($hog))->toBeGreaterThan(0);
});

it('masks sensitive query parameters of the request uri in a leak signal', function (): void {
    $lines = leakLines();
    $listener = new TrackOctaneMemoryDelta;
    $event = octaneEvent(Request::create('/dashboard?page=2&access_token=abc123', 'GET'));

    $listener->whenReceived($event);
    $hog = str_repeat('x', 8 * 1024 * 1024);
    $listener->whenTerminated($event);

    expect(strlen($hog))->toBeGreaterThan(0)
        ->and($lines->getArrayCopy())->toHaveCount(1)
        ->and($lines[0][1]['uri'])->toBe('http://localhost/dashboard?access_token=********&page=2');
});
