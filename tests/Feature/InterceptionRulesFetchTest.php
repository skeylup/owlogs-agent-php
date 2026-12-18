<?php

declare(strict_types=1);

use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Skeylup\OwlogsAgent\Support\InterceptionRules;
use Skeylup\OwlogsAgent\Tests\Support\RulesServer;

beforeEach(function (): void {
    config([
        'owlogs.rules.enabled' => true,
        'owlogs.api_key' => 'test-key',
        'owlogs.transport.ingest_url' => RulesServer::INGEST_URL,
        'owlogs.rules.url' => null,
    ]);

    $this->maskEmail = [['target' => 'context', 'path' => 'email', 'action' => 'mask']];
    $this->row = ['context' => ['email' => 'ada@example.com', 'n' => 1]];
    $this->hidden = ['context' => ['email' => '********', 'n' => 1]];
});

it('fetches the rules with the api key and keeps them, with their etag, in the cache', function (): void {
    RulesServer::fake([RulesServer::rules($this->maskEmail, '"v1"')]);

    $rules = (new InterceptionRules)->current();

    expect($rules->isEmpty())->toBeFalse()
        ->and($rules->apply($this->row))->toBe($this->hidden);

    Http::assertSentCount(1);
    Http::assertSent(fn ($request): bool => $request->url() === RulesServer::RULES_URL
        && $request->method() === 'GET'
        && $request->header('X-Api-Key') === ['test-key']
        && $request->header('If-None-Match') === []);

    $state = Cache::get(InterceptionRules::STATE_KEY);
    expect($state['etag'])->toBe('"v1"')
        ->and($state['rules'])->toHaveCount(1)
        ->and($state['failures'])->toBe(0)
        ->and($state['fetched_at'])->toBeLessThanOrEqual(time())
        ->and($state['next_attempt'])->toBeGreaterThan(time() + 590)
        ->and($state['next_attempt'])->toBeLessThanOrEqual(time() + 600)
        ->and(Cache::has(InterceptionRules::LOCK_KEY))->toBeFalse();
});

it('fetches with a 2 second timeout, connect and total, and follows no redirect', function (): void {
    RulesServer::fake([RulesServer::rules([])]);

    (new InterceptionRules)->current();

    expect(RulesServer::$rulesOptions['timeout'])->toBe(2)
        ->and(RulesServer::$rulesOptions['connect_timeout'])->toBe(2)
        ->and(RulesServer::$rulesOptions['allow_redirects'])->toBeFalse();
});

it('sends If-None-Match when it asks again, and a 304 keeps the rules', function (): void {
    RulesServer::fake([RulesServer::rules($this->maskEmail, '"v1"'), Http::response('', 304)]);
    (new InterceptionRules)->current();
    RulesServer::makeDue();

    $rules = (new InterceptionRules)->current();

    expect($rules->apply($this->row))->toBe($this->hidden)
        ->and(RulesServer::rulesCalls())->toHaveCount(2)
        ->and(RulesServer::rulesCalls()[1][0]->header('If-None-Match'))->toBe(['"v1"']);

    $state = Cache::get(InterceptionRules::STATE_KEY);
    expect($state['etag'])->toBe('"v1"')
        ->and($state['rules'])->toHaveCount(1)
        ->and($state['next_attempt'])->toBeGreaterThan(time() + 590);
});

it('replaces the rules by the new ones, and by none when the workspace has none left', function (): void {
    RulesServer::fake([RulesServer::rules($this->maskEmail, '"v1"'), RulesServer::rules([], '"v2"')]);
    (new InterceptionRules)->current();
    RulesServer::makeDue();

    $rules = (new InterceptionRules)->current();

    expect($rules->isEmpty())->toBeTrue()
        ->and($rules->apply($this->row))->toBe($this->row)
        ->and(Cache::get(InterceptionRules::STATE_KEY)['etag'])->toBe('"v2"');
});

it('keeps the last good rules and does not throw when a fetch fails', function (string $kind): void {
    RulesServer::fake([RulesServer::rules($this->maskEmail, '"v1"'), RulesServer::failure($kind)]);
    (new InterceptionRules)->current();
    RulesServer::makeDue();

    $rules = (new InterceptionRules)->current();

    expect($rules->apply($this->row))->toBe($this->hidden);

    // The next try comes in about a minute, and the rules and their etag are still there.
    $state = Cache::get(InterceptionRules::STATE_KEY);
    expect($state['etag'])->toBe('"v1"')
        ->and($state['rules'])->toHaveCount(1)
        ->and($state['failures'])->toBe(1)
        ->and($state['next_attempt'])->toBeGreaterThan(time() + 50)
        ->and($state['next_attempt'])->toBeLessThanOrEqual(time() + 60)
        ->and(RulesServer::$attempts)->toBe(2);
})->with(['a 500', 'a timeout', 'invalid JSON', 'an unexpected body', 'rules that are not a list', 'a redirect']);

it('applies no rules, and does not throw, when the very first fetch fails', function (string $kind): void {
    RulesServer::fake([RulesServer::failure($kind)]);

    $rules = (new InterceptionRules)->current();

    expect($rules->isEmpty())->toBeTrue()
        ->and($rules->apply($this->row))->toBe($this->row)
        ->and(Cache::get(InterceptionRules::STATE_KEY)['failures'])->toBe(1);
})->with(['a 500', 'a timeout', 'invalid JSON', 'an unexpected body']);

it('waits longer after each failure, from a minute up to ten', function (): void {
    RulesServer::fake(array_map(fn () => Http::response('boom', 500), range(1, 6)));

    $delays = [];
    foreach (range(1, 6) as $attempt) {
        (new InterceptionRules)->current();
        $delays[] = Cache::get(InterceptionRules::STATE_KEY)['next_attempt'] - time();
        RulesServer::makeDue();
    }

    foreach ([60, 120, 240, 480, 600, 600] as $index => $expected) {
        expect($delays[$index])->toBeGreaterThanOrEqual($expected - 2)->toBeLessThanOrEqual($expected);
    }
});

it('does not ask again within the delay after a failure', function (): void {
    RulesServer::fake([RulesServer::failure('a 500')]);

    (new InterceptionRules)->current();
    (new InterceptionRules)->current();
    (new InterceptionRules)->current();

    expect(RulesServer::rulesCalls())->toHaveCount(1);
});

it('backs off for an hour when the server refuses the key or has no rules', function (int $status): void {
    RulesServer::fake([RulesServer::rules($this->maskEmail), Http::response('', $status)]);
    (new InterceptionRules)->current();
    RulesServer::makeDue();

    $rules = (new InterceptionRules)->current();
    // Other workers, later in the same hour.
    (new InterceptionRules)->current();
    (new InterceptionRules)->current();

    expect($rules->apply($this->row))->toBe($this->hidden)
        ->and(RulesServer::rulesCalls())->toHaveCount(2)
        ->and(Cache::get(InterceptionRules::STATE_KEY)['next_attempt'])->toBeGreaterThan(time() + 3590);
})->with([401, 403, 404, 410]);

it('makes no HTTP call, keeps no state and applies nothing when disabled', function (): void {
    config(['owlogs.rules.enabled' => false]);
    Http::fake();

    $rules = (new InterceptionRules)->current();

    expect($rules->isEmpty())->toBeTrue()
        ->and((new InterceptionRules)->apply([$this->row]))->toBe([$this->row])
        ->and(Cache::has(InterceptionRules::STATE_KEY))->toBeFalse();
    Http::assertNothingSent();
});

it('shares one fetch between the workers of an application', function (): void {
    RulesServer::fake([RulesServer::rules($this->maskEmail)]);

    foreach ([new InterceptionRules, new InterceptionRules, new InterceptionRules] as $worker) {
        expect($worker->current()->apply($this->row))->toBe($this->hidden);
    }

    expect(RulesServer::rulesCalls())->toHaveCount(1);
});

it('makes one HTTP call when two workers race the refresh', function (): void {
    $rival = new InterceptionRules;
    $rivalSaw = null;
    // The rival reaches the refresh while the first worker is on the wire.
    RulesServer::fake([RulesServer::rules($this->maskEmail)], function () use ($rival, &$rivalSaw): void {
        $rivalSaw = $rival->current();
    });

    $first = (new InterceptionRules)->current();

    expect(RulesServer::rulesCalls())->toHaveCount(1)
        ->and($first->apply($this->row))->toBe($this->hidden)
        // It did not wait for the rules: it sends its rows as they are, the server applies them.
        ->and($rivalSaw->isEmpty())->toBeTrue()
        ->and(Cache::has(InterceptionRules::LOCK_KEY))->toBeFalse();

    // And once the rules are in, the rival has them without a call.
    expect($rival->current()->apply($this->row))->toBe($this->hidden)
        ->and(RulesServer::rulesCalls())->toHaveCount(1);
});

it('does not fetch while another worker holds the lock', function (): void {
    RulesServer::fake([RulesServer::rules($this->maskEmail)]);
    Cache::add(InterceptionRules::LOCK_KEY, 1, 30);

    $rules = (new InterceptionRules)->current();

    expect($rules->isEmpty())->toBeTrue();
    Http::assertNothingSent();
});

it('reads the state again under the lock, so a worker that lost the race does not fetch', function (): void {
    RulesServer::fake([RulesServer::rules($this->maskEmail)]);

    // Another worker stores fresh rules (and frees the lock) after this one found nothing, before it takes the lock.
    $fresh = ['etag' => '"v1"', 'rules' => $this->maskEmail, 'next_attempt' => time() + 600, 'fetched_at' => time(), 'failures' => 0];
    Event::listen(CacheMissed::class, function (CacheMissed $event) use (&$fresh): void {
        if ($event->key === InterceptionRules::STATE_KEY && $fresh !== null) {
            Cache::put(InterceptionRules::STATE_KEY, $fresh, 3600);
            $fresh = null;
        }
    });

    $rules = (new InterceptionRules)->current();

    expect($rules->apply($this->row))->toBe($this->hidden)
        ->and($fresh)->toBeNull();
    Http::assertNothingSent();
});

it('derives the rules url from the ingest url', function (?string $ingest, ?string $override, ?string $expected): void {
    config(['owlogs.transport.ingest_url' => $ingest, 'owlogs.rules.url' => $override]);

    expect(InterceptionRules::url())->toBe($expected);
})->with([
    'the ingest url' => ['https://owlogs.test/api/owlogs/ingest', null, 'https://owlogs.test/api/owlogs/rules'],
    'with a trailing slash' => ['https://owlogs.test/api/owlogs/ingest/', null, 'https://owlogs.test/api/owlogs/rules'],
    'the default ingest url' => [null, null, 'https://www.owlogs.com/api/owlogs/rules'],
    'an override' => ['https://owlogs.test/api/owlogs/ingest', 'https://rules.test/r', 'https://rules.test/r'],
    'an empty override' => ['https://owlogs.test/api/owlogs/ingest', '', 'https://owlogs.test/api/owlogs/rules'],
    'an ingest url that is not derivable' => ['https://owlogs.test/custom', null, null],
]);

it('uses OWLOGS_RULES_URL when it is set', function (): void {
    config(['owlogs.rules.url' => 'https://rules.test/mine']);
    Http::fake(['rules.test/*' => Http::response(['rules' => $this->maskEmail], 200, ['ETag' => '"v1"'])]);

    (new InterceptionRules)->current();

    Http::assertSent(fn ($request): bool => $request->url() === 'https://rules.test/mine');
});
