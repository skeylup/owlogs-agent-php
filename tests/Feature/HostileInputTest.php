<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Skeylup\OwlogsAgent\Contracts\HasLogContext;
use Skeylup\OwlogsAgent\Jobs\ShipBufferedLogsJob;
use Skeylup\OwlogsAgent\Middleware\AddLogContext;
use Skeylup\OwlogsAgent\Tests\Support\Context;
use Skeylup\OwlogsAgent\Transport\IngestCircuit;
use Skeylup\OwlogsAgent\Transport\InMemoryLogBufferStore;
use Skeylup\OwlogsAgent\Transport\LogBufferStore;
use Symfony\Component\HttpFoundation\Response;

/*
 * Whatever an application puts in a log call, the agent must neither break it
 * nor silently lose the row.
 */
beforeEach(function (): void {
    Bus::fake();
    Context::flush();
});

it('keeps logging when the context holds values JSON cannot represent', function (mixed $value): void {
    Log::channel('owlogs')->error('odd context', ['value' => $value, 'kept' => 'yes']);

    $row = flushedRows('odd context')[0];

    expect(json_decode($row['context'], true)['kept'])->toBe('yes');
})->with([
    'invalid UTF-8' => ["binary \xB1\x31"],
    'NAN' => [NAN],
    'INF' => [INF],
    'resource' => [fn () => fopen('php://memory', 'r')],
]);

it('never throws when a processor or the request context holds such values', function (mixed $value): void {
    Context::addHidden('measures', [['label' => 'x', 'duration_ms' => 1, 'meta' => ['v' => $value]]]);
    Context::addHidden('job_props', ['payload' => $value]);
    $handler = makeRemoteHandler(store: app(LogBufferStore::class));

    (new ReflectionMethod($handler, 'write'))->invoke($handler, makeLogRecord('odd extra', extra: ['blob' => $value]));
    $handler->flush();

    $row = app(LogBufferStore::class)->drain(10)[0];

    expect($row['extra'])->toBeString()
        ->and($row['measures'])->toBeString()
        ->and($row['job_props'])->toBeString()
        ->and(json_encode($row))->toBeString();
})->with([
    'invalid UTF-8' => ["binary \xB1\x31"],
    'NAN' => [NAN],
]);

it('captures request input holding invalid UTF-8', function (): void {
    $request = Request::create('/upload', 'POST', ['name' => "caf\xE9", 'kept' => 'yes']);

    (new AddLogContext)->handle($request, fn () => new Response('ok'));

    expect(json_decode((string) Context::getHidden('request_input'), true)['kept'])->toBe('yes');
});

it('stores the exception chain as a stacktrace, three causes deep at most', function (): void {
    $exception = new RuntimeException('level 0');
    foreach (range(1, 5) as $i) {
        $exception = new LogicException("level {$i}", 0, $exception);
    }

    Log::channel('owlogs')->error('chained', ['exception' => $exception, 'order' => 7]);
    $row = flushedRows('chained')[0];

    expect($row['stacktrace'])->toStartWith('LogicException: level 5')
        ->toContain('Caused by: LogicException: level 2')
        ->not->toContain('level 1')
        ->and(json_decode($row['context'], true))->toBe(['order' => 7]);
});

it('reduces objects in the context to safe summaries, at any depth', function (): void {
    $model = new class extends Model
    {
        protected $primaryKey = 'uid';
    };
    $model->setAttribute('uid', 12);
    $loggable = new class implements HasLogContext
    {
        public function toLogContext(): array
        {
            return ['plan' => 'pro'];
        }

        public function getLogContextKey(): int|string
        {
            return 1;
        }

        public function getLogContextLabel(): string
        {
            return 'Acme';
        }
    };

    Log::channel('owlogs')->info('objects', ['nested' => ['model' => $model, 'custom' => $loggable, 'other' => new ArrayObject]]);
    $context = json_decode(flushedRows('objects')[0]['context'], true)['nested'];

    expect($context['model'])->toBe(['_model' => $model::class, 'id' => 12])
        ->and($context['custom'])->toBe(['plan' => 'pro'])
        ->and($context['other'])->toBe(['_class' => ArrayObject::class]);
});

it('adds the logged-in user, the command and Livewire calls to extra', function (): void {
    $user = new class implements Authenticatable, HasLogContext
    {
        public function toLogContext(): array
        {
            return ['id' => 5];
        }

        public function getLogContextKey(): int|string
        {
            return 5;
        }

        public function getLogContextLabel(): string
        {
            return 'Jane';
        }

        public function getAuthIdentifierName()
        {
            return 'id';
        }

        public function getAuthIdentifier()
        {
            return 5;
        }

        public function getAuthPasswordName()
        {
            return 'password';
        }

        public function getAuthPassword()
        {
            return '';
        }

        public function getRememberToken()
        {
            return '';
        }

        public function setRememberToken($value) {}

        public function getRememberTokenName()
        {
            return '';
        }
    };
    auth()->guard()->setUser($user);
    Context::addHidden('command_name', 'app:sync');
    Context::addHidden('command_args', 'app:sync --force');
    Context::addHidden('livewire_calls', [['method' => 'save']]);

    Log::channel('owlogs')->info('enriched');
    $row = flushedRows('enriched')[0];
    $extra = json_decode($row['extra'], true);

    // The guard ran after the agent's middleware: the id comes from the user too.
    expect($row['user_id'])->toBe(5)
        ->and($extra['user'])->toBe(['id' => 5])
        ->and($extra['user_label'])->toBe('Jane')
        ->and($extra['command_name'])->toBe('app:sync')
        ->and($extra['command_args'])->toBe('app:sync --force')
        ->and($extra['livewire'])->toBe(['calls' => [['method' => 'save']]]);
});

it('keeps the user id of the context and never resolves the guard when the context has it all', function (): void {
    $resolved = 0;
    auth()->viaRequest('counting', function () use (&$resolved) {
        $resolved++;

        return null;
    });
    config(['auth.guards.counting' => ['driver' => 'counting'], 'auth.defaults.guard' => 'counting']);
    Context::addHidden('user_id', 42);
    Context::addHidden('user_context', ['team' => 'core']);

    Log::channel('owlogs')->info('known user');
    $row = flushedRows('known user')[0];

    expect($row['user_id'])->toBe(42)
        ->and($resolved)->toBe(0);
});

it('looks the guard up once per record when the context lacks the user', function (): void {
    $resolved = 0;
    auth()->viaRequest('counting', function () use (&$resolved) {
        $resolved++;

        return null;
    });
    config(['auth.guards.counting' => ['driver' => 'counting'], 'auth.defaults.guard' => 'counting']);
    auth()->forgetGuards();

    Log::channel('owlogs')->info('guest');
    $row = flushedRows('guest')[0];

    expect($row['user_id'])->toBeNull()
        ->and($resolved)->toBe(1);
});

it('flushes on its own once the hard ceiling is reached', function (string $setting, int $value, int $logs): void {
    config([$setting => $value, 'owlogs.dedup.enabled' => false]);
    $handler = makeRemoteHandler(store: app(LogBufferStore::class));

    foreach (range(1, $logs) as $i) {
        $handler->handle(makeLogRecord("line {$i}"));
    }

    expect($handler->bufferCount())->toBe(0)
        ->and($handler->bufferBytes())->toBe(0)
        ->and($handler->firstBufferedAt())->toBeNull()
        ->and(app(LogBufferStore::class)->size())->toBe($logs);
})->with([
    'row count' => ['owlogs.transport.batch_size', 2, 4],
    'bytes' => ['owlogs.transport.max_payload_bytes', 100, 1],
]);

it('stays silent when the buffer store fails', function (bool $tripped): void {
    $store = Mockery::mock(LogBufferStore::class);
    $store->shouldReceive('append')->once()->andThrow(new RuntimeException('disk full'));
    $handler = makeRemoteHandler(store: $store);
    $handler->handle(makeLogRecord('boom', lvl('Error')));
    if ($tripped) {
        IngestCircuit::trip(429, 'quota_exhausted');
    }

    $handler->flush();

    expect($handler->bufferCount())->toBe(0);
    Bus::assertNotDispatched(ShipBufferedLogsJob::class);
})->with(['circuit closed' => false, 'circuit tripped' => true]);

it('still buffers, stores and ships when the Cache is down', function (): void {
    foreach (['has', 'get', 'add', 'increment', 'decrement', 'put'] as $method) {
        Cache::shouldReceive($method)->andThrow(new RuntimeException('cache down'));
    }
    config(['owlogs.dedup.max_per_minute' => 1]);
    $handler = makeRemoteHandler(store: app(LogBufferStore::class));

    $handler->handle(makeLogRecord('first', lvl('Error')));
    $handler->handle(makeLogRecord('second', lvl('Error')));
    $handler->flush();

    expect(app(LogBufferStore::class)->size())->toBe(2);
    Bus::assertDispatched(ShipBufferedLogsJob::class);
});

it('does not throw when the queue backend refuses the ship job', function (): void {
    config(['owlogs.transport.connection' => 'does-not-exist']);
    Bus::swap(app(Dispatcher::class));
    $handler = makeRemoteHandler(store: app(LogBufferStore::class));
    $dispatcher = Mockery::mock(Dispatcher::class);
    $dispatcher->shouldReceive('dispatch')->andThrow(new RuntimeException('queue down'));
    app()->instance(Dispatcher::class, $dispatcher);

    $handler->handle(makeLogRecord('queued'));
    $handler->flush();

    expect(app(LogBufferStore::class)->size())->toBe(1);
});

it('does not flush again from inside its own flush', function (): void {
    $handler = null;
    $store = Mockery::mock(LogBufferStore::class);
    $store->shouldReceive('append')->once()->andReturnUsing(function () use (&$handler): void {
        $handler->handle(makeLogRecord('logged by the store'));
        $handler->flush();
    });
    $handler = makeRemoteHandler(store: $store);

    $handler->handle(makeLogRecord('first'));
    $handler->flush();

    expect($handler->bufferCount())->toBe(1);

    // Leave nothing behind for the shutdown flush.
    $handler->setStore(new InMemoryLogBufferStore);
    $handler->flush();
});

it('keeps logging when the context of a model throws', function (): void {
    $broken = new class implements HasLogContext
    {
        public function toLogContext(): array
        {
            throw new RuntimeException('no context');
        }

        public function getLogContextLabel(): string
        {
            throw new RuntimeException('no label');
        }
    };

    Log::channel('owlogs')->info('still here', ['order' => $broken]);

    expect(array_column(flushedRows('still'), 'message'))->toBe(['still here']);
});
