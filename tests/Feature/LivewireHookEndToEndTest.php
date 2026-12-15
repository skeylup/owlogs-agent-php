<?php

declare(strict_types=1);

use Skeylup\OwlogsAgent\Tests\Support\Context;
use Livewire\Livewire;

/**
 * Regression test for the boot-ordering bug: Livewire snapshots its
 * registered ComponentHooks during its own boot() via
 * ComponentHookRegistry::boot(). Hooks added in OwlogsAgentServiceProvider::boot()
 * land too late and silently never fire. This test goes through the full
 * Livewire dispatch path to catch that class of bug.
 */
beforeEach(function (): void {
    foreach (['livewire_label', 'livewire_calls', 'route_action'] as $key) {
        Context::forgetHidden($key);
    }
});

// The hook API exists on Livewire 3+ only; Livewire 2 (Laravel 8/9) has none.
if (livewireHooks()) {
    require_once __DIR__.'/../Fixtures/OwlogsHookTestComponent.php';
}

it('the registered ComponentHook fires through the real Livewire dispatch', function (): void {
    Livewire::component('owlogs-hook-test', OwlogsHookTestComponent::class);

    Livewire::test('owlogs-hook-test')->call('increment', 3);

    expect(Context::getHidden('livewire_label'))->toBe('owlogs-hook-test::increment');
    expect(Context::getHidden('route_action'))->toBe('owlogs-hook-test::increment');
    // URI must be rewritten by the hook itself — not deferred — so logs
    // emitted from within the component action capture the feature-level URI.
    expect(Context::getHidden('uri'))->toContain('/livewire — owlogs-hook-test::increment');

    $calls = Context::getHidden('livewire_calls');
    expect($calls)->toBeArray()->toHaveCount(1);
    expect($calls[0]['component'])->toBe('owlogs-hook-test');
    expect($calls[0]['method'])->toBe('increment');
    expect($calls[0]['params'])->toBe([3]);
})->skip(! livewireHooks(), 'Livewire 3+ is not installed');

it('hydrate-only requests still get labelled with the component name', function (): void {
    Livewire::component('owlogs-hook-test-hydrate', OwlogsHookTestComponent::class);

    Livewire::test('owlogs-hook-test-hydrate')->set('count', 5);

    expect(Context::getHidden('livewire_label'))->toBe('owlogs-hook-test-hydrate');
})->skip(! livewireHooks(), 'Livewire 3+ is not installed');
