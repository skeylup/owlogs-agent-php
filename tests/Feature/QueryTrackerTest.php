<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Skeylup\OwlogsAgent\OwlogsAgentServiceProvider;
use Skeylup\OwlogsAgent\QueryTracker;
use Skeylup\OwlogsAgent\Tests\Support\Context;

beforeEach(function (): void {
    Bus::fake();
    Context::flush();
    config([
        'owlogs.measure.n_plus_one_threshold' => 3,
        'database.connections.mysql.driver' => 'mysql',
        'database.connections.pgsql.driver' => 'pgsql',
    ]);
    // Callers are only reported for files below the application base path.
    app()->setBasePath(__DIR__);
});

function trackedQuery(string $sql, string $connection = 'mysql', float $time = 1.234): object
{
    return (object) ['sql' => $sql, 'bindings' => [], 'time' => $time, 'connectionName' => $connection];
}

/** @return list<array<string, mixed>> */
function measuresLabelled(string $label): array
{
    return array_values(array_filter(
        Context::getHidden('measures') ?? [],
        fn (array $m): bool => $m['label'] === $label,
    ));
}

it('records each query as a db measure with its duration, connection and caller', function (): void {
    (new QueryTracker)->track(trackedQuery('select * from `users`'));

    $measure = measuresLabelled('db')[0];

    expect($measure['duration_ms'])->toBe(1.23)
        ->and($measure['meta']['sql'])->toBe('select * from `users`')
        ->and($measure['meta']['connection'])->toBe('mysql')
        ->and($measure['meta']['caller'])->toStartWith('QueryTrackerTest.php:');
});

it('leaves the caller empty when no frame belongs to the application', function (): void {
    app()->setBasePath('/nonexistent-app');

    (new QueryTracker)->track(trackedQuery('select 1'));

    expect(measuresLabelled('db')[0]['meta']['caller'])->toBeNull();
});

it('skips the agent and system tables', function (string $sql): void {
    (new QueryTracker)->track(trackedQuery($sql));

    expect(Context::getHidden('measures'))->toBeNull();
})->with([
    'select * from `log_entries`',
    'select * from log_issues where id = ?',
    'select * from pg_catalog.pg_tables',
    'select * from information_schema.columns',
]);

it('keeps application tables whose name merely contains a system table name', function (string $sql): void {
    (new QueryTracker)->track(trackedQuery($sql));

    expect(measuresLabelled('db'))->toHaveCount(1);
})->with([
    'select * from `blog_entries`',
    'select * from `catalog_entries`',
    'select jpg_url from `images`',
    'select * from `blog_issues`',
]);

it('skips queries issued by migrations', function (): void {
    $root = sys_get_temp_dir().'/owlogs-app-'.uniqid();
    mkdir($root.'/database/migrations', 0755, true);
    $root = realpath($root);
    $file = $root.'/database/migrations/create_things.php';
    file_put_contents($file, '<?php $tracker->track($query);');
    app()->setBasePath($root);

    $tracker = new QueryTracker;
    $query = trackedQuery('create table things (id int)');
    require $file;

    unlink($file);
    rmdir($root.'/database/migrations');
    rmdir($root.'/database');
    rmdir($root);

    expect(Context::getHidden('measures'))->toBeNull();
});

it('reports an N+1 pattern once, as a measure, a warning and a callback', function (): void {
    $seen = [];
    config(['owlogs.measure.n_plus_one_callback' => function (array $pattern) use (&$seen): void {
        $seen[] = $pattern;
    }]);
    Context::addHidden('trace_id', 'trace-1');

    $tracker = new QueryTracker;
    foreach (range(1, 5) as $id) {
        $tracker->track(trackedQuery("select * from `posts` where `user_id` = {$id}"));
    }

    expect($seen)->toHaveCount(1)
        ->and($seen[0]['count'])->toBe(3)
        ->and($seen[0]['trace_id'])->toBe('trace-1')
        ->and(measuresLabelled('n+1'))->toHaveCount(1)
        ->and(array_values($tracker->getNPlusOnePatterns()))->toBe([5]);

    $rows = flushedRows('[n+1.detected]');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['level_name'])->toBe('WARNING')
        ->and($rows[0]['message'])->toStartWith('[n+1.detected] posts — QueryTrackerTest.php#');
});

it('names the table of the repeated statement', function (string $sql, string $table): void {
    $tracker = new QueryTracker;
    foreach (range(1, 3) as $i) {
        $tracker->track(trackedQuery($sql));
    }

    expect(flushedRows('[n+1.detected]')[0]['message'])->toStartWith("[n+1.detected] {$table} —");
})->with([
    'insert' => ['insert into `orders` (`a`) values (?)', 'orders'],
    'update' => ['update `invoices` set `a` = ?', 'invoices'],
    'no table' => ['select 1', 'unknown'],
]);

it('groups statements that differ only by their literals and IN list length', function (): void {
    $tracker = new QueryTracker;
    $tracker->track(trackedQuery("select * from t where name = 'a' and id in (?, ?)"));
    $tracker->track(trackedQuery("select * from t where name = 'bb' and id in (?)"));
    $tracker->track(trackedQuery('select * from t where name = "c" and id in (?,?,?)'));

    expect(array_values($tracker->getNPlusOnePatterns()))->toBe([3]);
});

it('does not merge different tables quoted with double quotes (PostgreSQL, SQLite)', function (): void {
    $tracker = new QueryTracker;
    foreach (['users', 'posts', 'teams'] as $table) {
        $tracker->track(trackedQuery("select * from \"{$table}\" where \"id\" = ? limit 1", 'pgsql'));
    }

    expect($tracker->getNPlusOnePatterns())->toBe([])
        ->and(measuresLabelled('n+1'))->toBe([]);
});

it('never lets a failing N+1 callback reach the application', function (): void {
    config(['owlogs.measure.n_plus_one_callback' => fn () => throw new RuntimeException('callback boom')]);

    $tracker = new QueryTracker;
    foreach (range(1, 4) as $i) {
        $tracker->track(trackedQuery('select * from `posts`'));
    }

    expect(measuresLabelled('n+1'))->toHaveCount(1);
});

it('resolves an invokable class given as the callback', function (): void {
    $spy = new class
    {
        public int $calls = 0;

        public function __invoke(array $pattern): void
        {
            $this->calls++;
        }
    };
    app()->instance($spy::class, $spy);
    config(['owlogs.measure.n_plus_one_callback' => $spy::class]);

    $tracker = new QueryTracker;
    foreach (range(1, 3) as $i) {
        $tracker->track(trackedQuery('select * from `posts`'));
    }

    expect($spy->calls)->toBe(1);
});

it('reset() forgets the counts so patterns do not leak across requests', function (): void {
    $tracker = new QueryTracker;
    $tracker->track(trackedQuery('select * from `posts`'));
    $tracker->track(trackedQuery('select * from `posts`'));
    $tracker->reset();
    $tracker->track(trackedQuery('select * from `posts`'));

    expect($tracker->getNPlusOnePatterns())->toBe([])
        ->and(measuresLabelled('n+1'))->toBe([]);
});

it('listens to database queries only when measure.db_queries is on, and resets on terminate', function (): void {
    $register = function (): void {
        (new ReflectionMethod(OwlogsAgentServiceProvider::class, 'registerAutoInstrumentation'))
            ->invoke(new OwlogsAgentServiceProvider(app()));
    };
    $run = fn () => event(new QueryExecuted('select * from `posts`', [], 1.0, DB::connection()));

    $register();
    $run();
    expect(app()->bound(QueryTracker::class))->toBeFalse()
        ->and(Context::getHidden('measures'))->toBeNull();

    config(['owlogs.measure.db_queries' => true]);
    $register();
    $run();
    $run();
    $run();

    expect(measuresLabelled('db'))->toHaveCount(3)
        ->and(app(QueryTracker::class)->getNPlusOnePatterns())->not->toBe([]);

    app()->terminate();

    expect(app(QueryTracker::class)->getNPlusOnePatterns())->toBe([]);
});
