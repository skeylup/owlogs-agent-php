<?php

declare(strict_types=1);

use Skeylup\OwlogsAgent\Measure;

beforeEach(function (): void {
    Measure::clear();
});

it('records a span with its duration and merges the start and stop meta', function (): void {
    Measure::start('generate_pdf', ['pages' => 3, 'format' => 'A4']);
    usleep(2000);
    $duration = Measure::stop('generate_pdf', ['pages' => 4]);

    expect($duration)->toBeGreaterThan(1.0)
        ->and(Measure::all())->toHaveCount(1)
        ->and(Measure::all()[0]['label'])->toBe('generate_pdf')
        ->and(Measure::all()[0]['duration_ms'])->toBe(round($duration, 2))
        ->and(Measure::all()[0]['meta'])->toBe(['pages' => 4, 'format' => 'A4']);
});

it('ignores stop() for a span that was never started or already stopped', function (): void {
    expect(Measure::stop('unknown'))->toBeNull();

    Measure::start('once');
    Measure::stop('once');

    expect(Measure::stop('once'))->toBeNull()
        ->and(Measure::all())->toHaveCount(1);
});

it('returns the closure result from track()', function (): void {
    expect(Measure::track('call_api', fn (): string => 'payload', ['target' => 'billing']))->toBe('payload')
        ->and(Measure::all()[0]['label'])->toBe('call_api')
        ->and(Measure::all()[0]['meta'])->toBe(['target' => 'billing']);
});

it('still records the span when the tracked closure throws, and lets the exception through', function (): void {
    expect(fn () => Measure::track('failing', fn () => throw new RuntimeException('boom')))
        ->toThrow(RuntimeException::class, 'boom');

    expect(array_column(Measure::all(), 'label'))->toBe(['failing']);
});

it('records checkpoints with a zero duration and sums only real durations', function (): void {
    Measure::checkpoint('cache_hit', ['key' => 'user:42']);
    Measure::start('work');
    Measure::stop('work');

    expect(Measure::all()[0])->toBe(['label' => 'cache_hit', 'duration_ms' => 0, 'meta' => ['key' => 'user:42']])
        ->and(Measure::totalMs())->toBe((float) Measure::all()[1]['duration_ms']);
});

it('clear() forgets recorded and pending spans', function (): void {
    Measure::checkpoint('a');
    Measure::start('pending');
    Measure::clear();

    expect(Measure::all())->toBe([])
        ->and(Measure::totalMs())->toEqual(0)
        ->and(Measure::stop('pending'))->toBeNull();
});
