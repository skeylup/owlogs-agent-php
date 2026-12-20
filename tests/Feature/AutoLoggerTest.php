<?php

declare(strict_types=1);

use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Verified;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Scheduling\Event as ScheduleEvent;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobRetryRequested;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Skeylup\OwlogsAgent\AutoLogger;
use Skeylup\OwlogsAgent\Tests\Support\Context;

/*
 * Each listener is driven by the framework event it subscribes to; the rows it
 * produces are read back from the buffer store.
 */
beforeEach(function (): void {
    Bus::fake();
    Context::flush();
});

class OwlogsReportController
{
    public function index(): void {}
}

/** Replace the boot-time listeners by a fresh set built from $config. */
function autoLog(array $config, array $events): void
{
    foreach ($events as $event) {
        Event::forget($event);
    }
    config(['owlogs.auto_log' => $config]);
    (new AutoLogger)->register();
}

function loggedUser(): User
{
    $user = new User;
    $user->forceFill(['id' => 3, 'email' => 'jane@example.test']);

    return $user;
}

/** @return list<string> */
function loggedMessages(): array
{
    return array_column(flushedRows(), 'message');
}

it('registers nothing when the agent is disabled', function (): void {
    config(['owlogs.enabled' => false]);
    autoLog(['auth_verified' => true], [Verified::class]);

    event(new Verified(loggedUser()));

    expect(loggedMessages())->toBe([]);
});

it('logs the authentication events', function (): void {
    $events = [Login::class, Failed::class, Logout::class, PasswordReset::class, Verified::class];
    autoLog([
        'auth_login' => true,
        'auth_failed' => true,
        'auth_logout' => true,
        'auth_password_reset' => true,
        'auth_verified' => true,
    ], $events);

    event(new Login('web', loggedUser(), false));
    event(new Failed('web', null, ['username' => 'mallory', 'password' => 'hunter2']));
    event(new Logout('web', loggedUser()));
    event(new PasswordReset(loggedUser()));
    event(new Verified(loggedUser()));
    $rows = flushedRows();

    expect(array_column($rows, 'message'))->toBe([
        'auth.login: jane@example.test',
        'auth.failed: mallory',
        'auth.logout: jane@example.test',
        'auth.password_reset: jane@example.test',
        'auth.email_verified: jane@example.test',
    ])->and(json_encode($rows))->not->toContain('hunter2');
});

it('logs a matched route that has a controller, not a closure', function (): void {
    autoLog(['route_matched' => true], [RouteMatched::class]);
    $request = Request::create('/reports');
    $controller = OwlogsReportController::class.'@index';

    $route = fn (string $uri, mixed $action) => (new Route(['GET'], $uri, $action))->setContainer(app());

    event(new RouteMatched($route('reports', ['uses' => $controller, 'controller' => $controller]), $request));
    event(new RouteMatched($route('ping', fn () => 'pong'), $request));

    expect(loggedMessages())->toBe(['route.matched: GET reports → OwlogsReportController@index']);
});

it('logs the job lifecycle, except for internal jobs', function (string $class, array $expected): void {
    $events = [JobProcessing::class, JobProcessed::class, JobFailed::class, JobExceptionOccurred::class, JobRetryRequested::class];
    autoLog([
        'job_started' => true,
        'job_completed' => true,
        'job_failed' => true,
        'job_retrying' => true,
    ], $events);
    $job = Mockery::mock(Job::class);
    $job->shouldReceive('resolveName')->andReturn($class);
    $job->shouldReceive('attempts')->andReturn(1);
    $job->shouldReceive('getQueue')->andReturn('default');
    $job->shouldReceive('hasFailed')->andReturn(false);
    $job->shouldReceive('isDeleted')->andReturn(false);

    event(new JobProcessing('redis', $job));
    event(new JobProcessed('redis', $job));
    event(new JobFailed('redis', $job, new RuntimeException('nope')));
    event(new JobExceptionOccurred('redis', $job, new RuntimeException('nope')));
    // As queue:retry does: the event carries the failed-job record.
    event(new JobRetryRequested((object) [
        'id' => 1,
        'connection' => 'redis',
        'queue' => 'default',
        'payload' => json_encode(['displayName' => $class]),
    ]));

    expect(loggedMessages())->toBe($expected);
})->with([
    'application job' => ['App\\Jobs\\SendInvoice', [
        'job.started: SendInvoice',
        'job.completed: SendInvoice',
        'job.failed: SendInvoice — nope',
        'job.exception: SendInvoice — nope',
        'job.retrying: SendInvoice',
    ]],
    'agent job' => ['Skeylup\\OwlogsAgent\\Jobs\\ShipBufferedLogsJob', []],
])->skip(! class_exists(JobRetryRequested::class), 'no JobRetryRequested on this Laravel');

it('logs job.exception as a warning while the job will be retried, as an error once final', function (string $kind, string $level): void {
    autoLog(['job_failed' => true], [JobFailed::class, JobExceptionOccurred::class]);
    $job = $kind === 'sync'
        ? Mockery::mock(Illuminate\Queue\Jobs\SyncJob::class)
        : Mockery::mock(Job::class);
    $job->shouldReceive('resolveName')->andReturn('App\\Jobs\\SendInvoice');
    $job->shouldReceive('attempts')->andReturn(1);
    $job->shouldReceive('hasFailed')->andReturn($kind === 'failed');
    $job->shouldReceive('isDeleted')->andReturn($kind === 'deleted');

    event(new JobExceptionOccurred('redis', $job, new RuntimeException('boom https://user:pw@api.test/x?token=sekret')));
    $rows = flushedRows('job.exception');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['message'])->toBe('job.exception: SendInvoice — boom https://api.test/x')
        ->and(strtolower($rows[0]['level_name']))->toBe($level)
        ->and(json_encode($rows))->not->toContain('sekret')->not->toContain('pw@');
})->with([
    'retried' => ['retried', 'warning'],
    'final (failed)' => ['failed', 'error'],
    'final (deleted)' => ['deleted', 'error'],
    'sync' => ['sync', 'error'],
]);

it('keeps job.failed as an error and redacts urls in its message', function (): void {
    autoLog(['job_failed' => true], [JobFailed::class, JobExceptionOccurred::class]);
    $job = Mockery::mock(Job::class);
    $job->shouldReceive('resolveName')->andReturn('App\\Jobs\\SendInvoice');
    $job->shouldReceive('attempts')->andReturn(3);
    $job->shouldReceive('getQueue')->andReturn('default');

    event(new JobFailed('redis', $job, new RuntimeException('GET https://api.test/x?api_key=sekret failed')));
    $rows = flushedRows('job.failed');

    expect($rows[0]['message'])->toBe('job.failed: SendInvoice — GET https://api.test/x failed')
        ->and(strtolower($rows[0]['level_name']))->toBe('error');
});

it('logs committed and rolled back transactions',function (): void {
    autoLog(['db_transaction' => true], [TransactionCommitted::class, TransactionRolledBack::class]);

    event(new TransactionCommitted(DB::connection()));
    event(new TransactionRolledBack(DB::connection()));

    expect(loggedMessages())->toBe(['db.transaction.committed', 'db.transaction.rolled_back']);
});

it('reports slow queries, keeping tables that merely resemble the agent one', function (): void {
    autoLog(['slow_query' => true, 'slow_query_ms' => 100], [QueryExecuted::class]);
    $run = fn (string $sql, float $time) => event(new QueryExecuted($sql, [], $time, DB::connection()));

    $run('select * from `log_entries`', 900);
    $run('select * from `blog_entries`', 900);
    $run('select * from `orders`', 5);

    expect(loggedMessages())->toBe(['db.slow_query: 900ms — select * from `blog_entries`']);
});

it('logs cache hits and misses when enabled', function (): void {
    autoLog(['cache_hit' => true, 'cache_miss' => true], [CacheHit::class, CacheMissed::class]);
    $make = function (string $class, array $extra): object {
        $event = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $event->key = 'user:1';
        foreach ($extra as $name => $value) {
            // Older Laravel events carry no store name.
            if (property_exists($event, $name)) {
                $event->{$name} = $value;
            }
        }

        return $event;
    };

    event($make(CacheHit::class, ['storeName' => 'redis', 'value' => 1]));
    event($make(CacheMissed::class, ['storeName' => 'redis']));

    expect(loggedMessages())->toBe(['cache.hit: user:1', 'cache.miss: user:1']);
});

it('survives cache logging being on: its own cache reads are not logged', function (): void {
    config(['owlogs.auto_log.cache_miss' => true, 'owlogs.auto_log.cache_hit' => true]);
    (new AutoLogger)->register();

    Cache::get('user:1');

    expect(loggedMessages())->toBe(['cache.miss: user:1']);
});

it('logs a mail being sent, with its recipients, through the real mailer', function (): void {
    config(['mail.default' => 'array', 'mail.mailers.array' => ['transport' => 'array'], 'mail.from.address' => 'app@example.test']);

    Mail::raw('Hello', fn ($mail) => $mail->to('jane@example.test')->subject('Invoice'));
    $rows = flushedRows('mail.');

    expect(array_column($rows, 'message'))->toBe([
        'mail.sending: jane@example.test — Invoice',
        'mail.sent: jane@example.test — Invoice',
    ])->and(json_decode($rows[0]['context'], true)['from'])->toBe(['app@example.test']);
});

it('logs failed outgoing requests only', function (): void {
    autoLog(['http_client' => true], [ResponseReceived::class, ConnectionFailed::class]);
    Http::fake([
        'api.test/ok' => Http::response('fine', 200),
        'api.test/down' => Http::response('boom', 503),
    ]);

    Http::get('https://api.test/ok');
    Http::get('https://api.test/down');
    $request = new Illuminate\Http\Client\Request(new GuzzleHttp\Psr7\Request('GET', 'https://api.test/gone'));
    $failed = (new ReflectionClass(ConnectionFailed::class))->newInstanceWithoutConstructor();
    $failed->request = $request;
    event($failed);

    expect(loggedMessages())->toBe([
        'http.error: 503 GET https://api.test/down',
        'http.connection_failed: GET https://api.test/gone',
    ]);
});

it('logs http errors at the level of their status', function (int $status, string $level): void {
    autoLog(['http_client' => true], [ResponseReceived::class, ConnectionFailed::class]);
    Http::fake(['api.test/*' => Http::response('x', $status)]);

    Http::get('https://api.test/a');
    $rows = flushedRows('http.error');

    expect($rows)->toHaveCount(1)
        ->and(strtolower($rows[0]['level_name']))->toBe($level)
        ->and(json_decode($rows[0]['context'], true)['status'])->toBe($status);
})->with([
    '404' => [404, 'error'],
    '429' => [429, 'warning'],
    '503' => [503, 'warning'],
]);

it('logs a connection failure as a warning with its redacted, shortened cause', function (): void {
    autoLog(['http_client' => true], [ResponseReceived::class, ConnectionFailed::class]);
    $request = new Illuminate\Http\Client\Request(new GuzzleHttp\Psr7\Request('GET', 'https://api.test/gone'));
    $failed = (new ReflectionClass(ConnectionFailed::class))->newInstanceWithoutConstructor();
    $failed->request = $request;
    $failed->exception = new Illuminate\Http\Client\ConnectionException(
        'cURL error 7: Failed to connect to api.test port 443 after 5 ms: Could not connect to server for https://bob:hunter2@api.test/gone?token=abc123 (see https://example.test/libcurl-errors.html)'
    );
    event($failed);
    $rows = flushedRows('http.connection_failed');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['message'])->toBe('http.connection_failed: GET https://api.test/gone — cURL error 7: Failed to connect to api.test port 443 after 5 ms: Could not connect to server for https://api.test/gone')
        ->and(strtolower($rows[0]['level_name']))->toBe('warning')
        ->and(json_decode($rows[0]['context'], true)['error'])->toStartWith('cURL error 7')
        ->and(json_encode($rows))->not->toContain('hunter2')->not->toContain('abc123')->not->toContain('(see');
})->skip(! property_exists(ConnectionFailed::class, 'exception'), 'no exception on ConnectionFailed on this Laravel');

it('keeps a connection failure without exception as a bare warning', function (): void {
    autoLog(['http_client' => true], [ResponseReceived::class, ConnectionFailed::class]);
    $failed = (new ReflectionClass(ConnectionFailed::class))->newInstanceWithoutConstructor();
    $failed->request = new Illuminate\Http\Client\Request(new GuzzleHttp\Psr7\Request('GET', 'https://api.test/gone'));
    event($failed);
    $rows = flushedRows('http.connection_failed');

    expect($rows[0]['message'])->toBe('http.connection_failed: GET https://api.test/gone')
        ->and(strtolower($rows[0]['level_name']))->toBe('warning')
        ->and(json_decode($rows[0]['context'], true))->not->toHaveKey('error');
});

it('logs a failed scheduled task',function (): void {
    autoLog(['schedule' => true], [ScheduledTaskFailed::class]);
    $task = Mockery::mock(ScheduleEvent::class);
    $task->command = 'reports:send';

    event(new ScheduledTaskFailed($task, new RuntimeException('nope')));

    expect(loggedMessages())->toBe(['schedule.failed: reports:send — nope']);
});

it('logs model changes with masked and truncated attributes, for the listed models only', function (): void {
    $events = ['eloquent.created:*', 'eloquent.updated:*', 'eloquent.deleted:*'];
    $invoice = new class extends Model
    {
        protected $guarded = [];
    };
    autoLog(['model_changes' => true, 'model_changes_models' => [$invoice::class]], $events);
    $other = new class extends Model {};

    $invoice->forceFill(['id' => 1, 'password' => 'hunter2', 'note' => str_repeat('a', 300)]);
    foreach ([$invoice, $other] as $model) {
        event('eloquent.created: '.$model::class, [$model]);
        event('eloquent.updated: '.$model::class, [$model]);
        event('eloquent.deleted: '.$model::class, [$model]);
    }
    $rows = flushedRows();

    expect($rows)->toHaveCount(3)
        ->and($rows[0]['message'])->toStartWith('model.created: ')
        ->and($rows[1]['message'])->toContain('#1 [id, password, note]')
        ->and($rows[2]['message'])->toStartWith('model.deleted: ')
        ->and($rows[0]['context'])->not->toContain('hunter2')
        ->and(mb_strlen(json_decode($rows[0]['context'], true)['attributes']['note']))->toBeLessThan(210);
});

it('logs a cache read whose key is not a string', function (): void {
    config(['owlogs.auto_log.cache_miss' => true, 'owlogs.auto_log.cache_hit' => true]);
    (new AutoLogger)->register();

    Cache::get(42);

    expect(loggedMessages())->toBe(['cache.miss: 42']);
});

it('masks sensitive query parameters of failed outgoing request urls', function (): void {
    autoLog(['http_client' => true], [ResponseReceived::class, ConnectionFailed::class]);
    $request = new Illuminate\Http\Client\Request(new GuzzleHttp\Psr7\Request('GET', 'https://api.test/gone?page=2&api_key=abc123'));
    $failed = (new ReflectionClass(ConnectionFailed::class))->newInstanceWithoutConstructor();
    $failed->request = $request;
    event($failed);

    $rows = flushedRows('http.connection_failed');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['message'])->not->toContain('abc123')
        ->and($rows[0]['context'])->not->toContain('abc123')
        ->and(json_decode($rows[0]['context'], true)['url'])->toBe('https://api.test/gone?page=2&api_key=********');
});
