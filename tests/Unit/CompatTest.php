<?php

declare(strict_types=1);

use Skeylup\OwlogsAgent\Breadcrumb;
use Skeylup\OwlogsAgent\Compat\ContextShim;
use Skeylup\OwlogsAgent\Compat\IdShim;
use Skeylup\OwlogsAgent\Flushing\RuntimeDetector;

/** Force (or restore) the static store used on Laravel 8-10, on any version. */
function forceContextPolyfill(?bool $available): void
{
    (new ReflectionProperty(ContextShim::class, 'available'))->setValue(null, $available);
}

it('keeps hidden values in the polyfill the way Laravel Context does', function (): void {
    forceContextPolyfill(false);
    ContextShim::flushPolyfill();

    try {
        ContextShim::addHidden('a', 1);
        ContextShim::addHiddenIf('a', 2);
        ContextShim::addHiddenIf('b', 3);
        ContextShim::pushHidden('list', 'x');
        ContextShim::pushHidden('list', 'y');
        ContextShim::pushHidden('a', 4);

        $hydrated = false;
        ContextShim::hydrated(function () use (&$hydrated): void {
            $hydrated = true;
        });

        expect(ContextShim::allHidden())->toBe(['a' => [1, 4], 'b' => 3, 'list' => ['x', 'y']])
            ->and(ContextShim::getHidden('missing', 'fallback'))->toBe('fallback')
            ->and(ContextShim::hasHidden('b'))->toBeTrue()
            ->and($hydrated)->toBeFalse();

        ContextShim::forgetHidden('b');

        expect(ContextShim::hasHidden('b'))->toBeFalse();
    } finally {
        ContextShim::flushPolyfill();
        forceContextPolyfill(null);
    }
});

it('generates distinct 26-character identifiers', function (): void {
    $first = IdShim::ulid();
    $second = IdShim::ulid();

    expect($first)->toMatch('/^[0-9A-Za-z]{26}$/')
        ->and($second)->not->toBe($first);
});

it('keeps the retired Breadcrumb API callable as a no-op', function (): void {
    Breadcrumb::add('checkout', 'step 1');
    Breadcrumb::clear();

    expect(Breadcrumb::all())->toBe([]);
});

it('reads the Octane server from the environment, then from the config', function (): void {
    $previous = $_SERVER['OCTANE_SERVER'] ?? null;
    unset($_SERVER['OCTANE_SERVER']);

    config(['octane.server' => null]);
    expect(RuntimeDetector::octaneServer())->toBeNull();

    config(['octane.server' => 'roadrunner']);
    expect(RuntimeDetector::octaneServer())->toBe('roadrunner');

    $_SERVER['OCTANE_SERVER'] = 'swoole';
    expect(RuntimeDetector::octaneServer())->toBe('swoole');

    if ($previous === null) {
        unset($_SERVER['OCTANE_SERVER']);
    } else {
        $_SERVER['OCTANE_SERVER'] = $previous;
    }
});
