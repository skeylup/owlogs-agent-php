<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Skeylup\OwlogsAgent\Transport\IngestCircuit;

it('stays closed and silent when the Cache backend is down', function (): void {
    foreach (['put', 'has', 'get', 'add', 'increment', 'pull', 'forget'] as $method) {
        Cache::shouldReceive($method)->andThrow(new RuntimeException('cache down'));
    }

    IngestCircuit::trip(429, 'quota_exhausted');
    IngestCircuit::recordDropped('stale', 2);
    IngestCircuit::reset();

    expect(IngestCircuit::isTripped())->toBeFalse()
        ->and(IngestCircuit::state())->toBeNull()
        ->and(IngestCircuit::inRecoveryWindow())->toBeFalse()
        ->and(IngestCircuit::claimDropped())->toBe([]);
});

it('returns no state for a corrupted trip payload', function (mixed $payload): void {
    Cache::put(IngestCircuit::CACHE_KEY, $payload, 60);

    expect(IngestCircuit::state())->toBeNull();
})->with(['not json' => '{nope', 'scalar json' => '12', 'not a string' => 12]);

it('fills the gaps of a partial trip payload', function (): void {
    Cache::put(IngestCircuit::CACHE_KEY, '{}', 60);

    expect(IngestCircuit::state())->toBe(['status' => 0, 'reason' => null, 'tripped_at' => null]);
});

it('never reports itself tripped when disabled', function (): void {
    IngestCircuit::trip(403, 'subscription_required');
    config(['owlogs.transport.circuit.enabled' => false]);

    expect(IngestCircuit::isTripped())->toBeFalse();
});

it('tallies only known drop reasons and positive counts', function (): void {
    IngestCircuit::recordDropped('unknown', 3);
    IngestCircuit::recordDropped('stale', 0);
    IngestCircuit::recordDropped('stale', -1);
    IngestCircuit::recordDropped('stale', 2);
    IngestCircuit::recordDropped('stale');

    expect(IngestCircuit::claimDropped())->toBe(['stale' => 3])
        ->and(IngestCircuit::claimDropped())->toBe([]);
});
