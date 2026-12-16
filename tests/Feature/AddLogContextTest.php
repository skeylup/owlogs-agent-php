<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Validation\ValidationException;
use Skeylup\OwlogsAgent\Contracts\HasLogContext;
use Skeylup\OwlogsAgent\Middleware\AddLogContext;
use Skeylup\OwlogsAgent\Tests\Support\Context;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    Bus::fake();
    Context::flush();
});

function passThrough(Request $request): Response
{
    return (new AddLogContext)->handle($request, fn () => new Response('ok'));
}

it('adds nothing when the agent is disabled', function (): void {
    config(['owlogs.enabled' => false]);

    $response = passThrough(Request::create('/x'));

    expect($response->headers->has('X-Trace-Id'))->toBeFalse()
        ->and(Context::getHidden('trace_id'))->toBeNull();
});

it('records only the fields left enabled', function (): void {
    config(['owlogs.fields' => array_fill_keys(array_keys(config('owlogs.fields')), false)]);

    $response = passThrough(Request::create('/x', 'POST', ['a' => 1]));

    expect($response->headers->has('X-Trace-Id'))->toBeFalse();

    foreach (['trace_id', 'span_id', 'uri', 'ip', 'request_input', 'duration_ms', 'user_id'] as $key) {
        expect(Context::getHidden($key))->toBeNull();
    }
});

it('ignores blank or non-string ignored_uris entries', function (): void {
    config(['owlogs.ignored_uris' => [null, '', 12, '/health*']]);

    passThrough(Request::create('/orders'));
    expect(Context::getHidden('trace_id'))->toBeString();

    Context::flush();
    passThrough(Request::create('/healthz'));
    expect(Context::getHidden('trace_id'))->toBeNull();
});

it('captures redacted input, without framework noise, capped at 4096 characters', function (): void {
    passThrough(Request::create('/x', 'PUT', [
        'password' => 'hunter2',
        '_token' => 'csrf',
        'components' => ['snapshot'],
        'note' => str_repeat('é', 5000),
    ]));

    $input = Context::getHidden('request_input');

    expect(mb_strlen($input))->toBe(4096)
        ->and($input)->not->toContain('hunter2')
        ->and($input)->not->toContain('csrf')
        ->and($input)->not->toContain('snapshot');
});

it('captures no input for reads or empty submissions', function (string $method, array $input): void {
    passThrough(Request::create('/x', $method, $input));

    expect(Context::getHidden('request_input'))->toBeNull();
})->with([
    'GET' => ['GET', ['q' => 'x']],
    'POST with only the token' => ['POST', ['_token' => 'csrf']],
]);

it('takes the route name and action, resolved before or after the handler', function (bool $early): void {
    $request = Request::create('/reports');
    $route = (new Route(['GET'], 'reports', ['uses' => 'App\\Http\\ReportController@index', 'controller' => 'App\\Http\\ReportController@index']))
        ->name('reports.index');
    $bind = fn () => $request->setRouteResolver(fn () => $route);
    if ($early) {
        $bind();
    }

    (new AddLogContext)->handle($request, function () use ($bind): Response {
        $bind();

        return new Response('ok');
    });

    expect(Context::getHidden('route_name'))->toBe('reports.index')
        ->and(Context::getHidden('route_action'))->toBe('App\\Http\\ReportController@index');
})->with(['before' => true, 'after' => false]);

it('records the authenticated user and its log context', function (): void {
    $user = new class extends User implements HasLogContext
    {
        public function toLogContext(): array
        {
            return ['team' => 'core'];
        }

        public function getLogContextKey(): int|string
        {
            return 9;
        }

        public function getLogContextLabel(): string
        {
            return 'Ada';
        }
    };
    $user->setAttribute('id', 9);
    $request = Request::create('/me');
    $request->setUserResolver(fn () => $user);

    passThrough($request);

    expect(Context::getHidden('user_id'))->toBe(9)
        ->and(Context::getHidden('user_context'))->toBe(['team' => 'core'])
        ->and(Context::getHidden('user_label'))->toBe('Ada');
});

it('runs the custom URI resolver, given as a closure or a class', function (bool $asClass): void {
    $resolver = new class
    {
        public function __invoke(Request $request, array $fields): void
        {
            Context::addHidden('uri', 'custom '.$request->path());
        }
    };
    app()->instance($resolver::class, $resolver);
    config(['owlogs.uri_resolver' => $asClass ? $resolver::class : Closure::fromCallable($resolver)]);

    passThrough(Request::create('/orders/1'));

    expect(Context::getHidden('uri'))->toBe('custom orders/1');
})->with(['closure' => false, 'class' => true]);

// Named cases rather than closures in the dataset: Pest 1 resolves those early.
it('logs an escaping exception with the status Laravel would answer, then re-throws it', function (string $case, int $status): void {
    $exception = match ($case) {
        'validation' => ValidationException::withMessages(['a' => 'required']),
        'authentication' => new AuthenticationException,
        'authorization' => new AuthorizationException,
        'csrf' => new TokenMismatchException,
    };

    expect(fn () => (new AddLogContext)->handle(Request::create('/x'), fn () => throw $exception))
        ->toThrow($exception::class);

    // A validation failure has its own line, with its fields.
    [$kind, $expected] = $case === 'validation'
        ? ['validation.failed', 'validation.failed: GET x']
        : ['http.rejected', "http.rejected: {$status} GET x"];
    $rows = flushedRows($kind);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['message'])->toStartWith($expected);
})->with([
    ['validation', 422],
    ['authentication', 401],
    ['authorization', 403],
    ['csrf', 419],
]);

it('leaves server errors that escape to Laravel reporting', function (): void {
    expect(fn () => (new AddLogContext)->handle(Request::create('/x'), fn () => throw new LogicException('bug')))
        ->toThrow(LogicException::class);

    expect(flushedRows('http.rejected'))->toBe([]);
});
