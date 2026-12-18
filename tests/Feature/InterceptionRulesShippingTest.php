<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Skeylup\OwlogsAgent\Jobs\ShipBufferedLogsJob;
use Skeylup\OwlogsAgent\Support\InterceptionRules;
use Skeylup\OwlogsAgent\Tests\Support\RulesServer;
use Skeylup\OwlogsAgent\Transport\InMemoryLogBufferStore;
use Skeylup\OwlogsAgent\Transport\LogBufferStore;

beforeEach(function (): void {
    $this->store = new InMemoryLogBufferStore;
    $this->app->instance(LogBufferStore::class, $this->store);
    $this->app->forgetInstance(InterceptionRules::class);

    config([
        'owlogs.rules.enabled' => true,
        'owlogs.api_key' => 'test-key',
        'owlogs.transport.ingest_url' => RulesServer::INGEST_URL,
        'owlogs.rules.url' => null,
    ]);

    // A row as the agent buffers it: the JSON columns hold JSON text.
    $this->row = [
        'message' => 'User ada@example.com signed in',
        'level' => 200,
        'level_name' => 'INFO',
        'logged_at' => '2026-12-18 10:00:00.000',
        'uri' => '/reset?token=abc&step=2',
        'ip' => '203.0.113.24',
        'user_agent' => 'Mozilla/5.0',
        'user_id' => 42,
        'context' => '{"user":{"email":"ada@example.com","name":"Ada"},"order":7}',
        'extra' => '{"user":{"id":42,"name":"Ada"}}',
        'request_input' => '{"email":"ada@example.com","note":"x"}',
        'measures' => '[{"label":"request","ms":12}]',
    ];

    $this->rules = [
        ['target' => 'context', 'path' => 'user.email', 'action' => 'mask'],
        ['target' => 'json', 'path' => '**.name', 'action' => 'drop'],
        ['target' => 'request_input', 'path' => 'email', 'action' => 'partial'],
        ['target' => 'uri', 'path' => 'token', 'action' => 'mask'],
        ['target' => 'ip', 'path' => null, 'action' => 'partial'],
        ['target' => 'user_agent', 'path' => null, 'action' => 'drop'],
        ['target' => 'user_id', 'path' => null, 'action' => 'mask'],
        // Left to the server, which holds the key.
        ['target' => 'context', 'path' => 'order', 'action' => 'hash'],
    ];
});

it('applies the rules to every row before the payload is built', function (): void {
    RulesServer::fake([RulesServer::rules($this->rules)]);
    $this->store->append([$this->row, $this->row]);

    (new ShipBufferedLogsJob)->handle($this->store);

    $hidden = array_replace($this->row, [
        'uri' => '/reset?token=********&step=2',
        'ip' => '203.0.113.0',
        'user_agent' => null,
        'user_id' => '********',
        'context' => '{"user":{"email":"********"},"order":7}',
        'extra' => '{"user":{"id":"********"}}',
        'request_input' => '{"email":"***@example.com","note":"x"}',
    ]);

    $batches = RulesServer::ingested();
    expect($batches)->toHaveCount(1)
        ->and($batches[0]['logs'])->toBe([$hidden, $hidden])
        // The column no rule reached is sent as it was.
        ->and($batches[0]['logs'][0]['measures'])->toBe($this->row['measures'])
        ->and($this->store->size())->toBe(0);

    // The rules are fetched first, and the batch id is the one of the body that was sent.
    $calls = Http::recorded();
    expect($calls)->toHaveCount(2)
        ->and($calls[0][0]->url())->toBe(RulesServer::RULES_URL)
        ->and($calls[1][0]->url())->toBe(RulesServer::INGEST_URL)
        ->and($calls[1][0]->header('X-Owlogs-Batch-Id'))->toBe([hash('sha256', (string) gzdecode($calls[1][0]->body()))]);
});

it('does not send what a rule drops, in any chunk', function (): void {
    config(['owlogs.transport.max_payload_bytes' => 10]);
    RulesServer::fake([RulesServer::rules($this->rules)]);
    $this->store->append([$this->row, $this->row, $this->row]);

    (new ShipBufferedLogsJob)->handle($this->store);

    $batches = RulesServer::ingested();
    expect($batches)->toHaveCount(3)
        ->and(RulesServer::rulesCalls())->toHaveCount(1);
    foreach ($batches as $batch) {
        expect($batch['logs'][0]['user_agent'])->toBeNull()
            ->and($batch['logs'][0]['ip'])->toBe('203.0.113.0');
    }
});

it('sends the rows as they are, and does not fail, when the rules cannot be fetched', function (): void {
    RulesServer::fake([RulesServer::failure('a 500')]);
    $this->store->append([$this->row]);

    (new ShipBufferedLogsJob)->handle($this->store);

    expect(RulesServer::ingested())->toHaveCount(1)
        ->and(RulesServer::ingested()[0]['logs'])->toBe([$this->row])
        ->and($this->store->size())->toBe(0);
});

it('fetches the rules once for the ship jobs that follow', function (): void {
    RulesServer::fake([RulesServer::rules($this->rules)]);

    foreach ([1, 2, 3] as $_) {
        $this->store->append([$this->row]);
        // A new job on a worker that already knows the rules, and one that starts fresh.
        $this->app->forgetInstance(InterceptionRules::class);
        (new ShipBufferedLogsJob)->handle($this->store);
    }

    expect(RulesServer::rulesCalls())->toHaveCount(1)
        ->and(RulesServer::ingested())->toHaveCount(3)
        ->and(RulesServer::ingested()[2]['logs'][0]['ip'])->toBe('203.0.113.0');
});

it('does not fetch the rules without an api key or when they are disabled', function (array $config, int $sent): void {
    config($config);
    RulesServer::fake([RulesServer::rules($this->rules)]);
    $this->store->append([$this->row]);

    (new ShipBufferedLogsJob)->handle($this->store);

    expect(RulesServer::rulesCalls())->toHaveCount(0)
        ->and(Cache::has(InterceptionRules::STATE_KEY))->toBeFalse()
        // Disabled, the row goes out as it is; without a key nothing goes out.
        ->and(RulesServer::ingested())->toHaveCount($sent);
})->with([
    'no api key' => [['owlogs.api_key' => ''], 0],
    'disabled' => [['owlogs.rules.enabled' => false], 1],
]);

it('never calls the rules url while logging', function (): void {
    Bus::fake();
    RulesServer::fake([RulesServer::rules($this->rules)]);

    Log::channel('owlogs')->info('hello ada@example.com', ['email' => 'ada@example.com']);
    Log::channel('owlogs')->error('boom');
    $rows = flushedRows('hello');

    // The rows were flushed and a ship job queued: that is where the rules are fetched.
    Bus::assertDispatched(ShipBufferedLogsJob::class);
    Http::assertNothingSent();
    expect(Cache::has(InterceptionRules::STATE_KEY))->toBeFalse()
        // Rows reach the buffer as they were logged: the rules apply when they are sent.
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]['context'])->toContain('ada@example.com');
});

it('does not touch the rules when the job has nothing to send', function (): void {
    RulesServer::fake([RulesServer::rules($this->rules)]);

    (new ShipBufferedLogsJob)->handle($this->store);

    Http::assertNothingSent();
});
