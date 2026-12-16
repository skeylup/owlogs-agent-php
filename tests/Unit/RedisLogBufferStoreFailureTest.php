<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Redis;
use Skeylup\OwlogsAgent\Transport\RedisLogBufferStore;

/*
 * Failure paths, with a mocked Redis facade: they need no server and no
 * phpredis extension.
 */

it('never lets a Redis failure reach the caller', function (): void {
    Redis::shouldReceive('connection')->times(4)->andThrow(new RuntimeException('redis down'));
    $store = new RedisLogBufferStore('default', 'owlogs:buffer');

    $store->append([['n' => 1]]);
    $store->clear();

    expect($store->drain(10))->toBe([])
        ->and($store->size())->toBe(0);
});

it('does not reach Redis when there is nothing to do', function (): void {
    Redis::shouldReceive('connection')->never();
    $store = new RedisLogBufferStore('default', 'owlogs:buffer');

    $store->append([]);
    $store->append([['n' => INF]]);

    expect($store->drain(0))->toBe([]);
});

it('pushes the encodable rows with the max_rows cap', function (): void {
    config(['owlogs.transport.buffer.max_rows' => 7]);
    $sent = [];
    Redis::shouldReceive('connection->eval')->once()->andReturnUsing(function (mixed ...$args) use (&$sent): int {
        $sent = $args;

        return 1;
    });

    (new RedisLogBufferStore('default', 'owlogs:buffer'))
        ->append([['n' => 1], ['n' => NAN], ['n' => "\xB1"]]);

    expect(array_slice($sent, 1))->toBe([1, 'owlogs:buffer', 7, '{"n":1}', "{\"n\":\"\u{FFFD}\"}"]);
});

it('skips corrupted entries and unexpected replies when draining', function (mixed $reply, array $expected): void {
    Redis::shouldReceive('connection->eval')->once()->andReturn($reply);

    expect((new RedisLogBufferStore('default', 'owlogs:buffer'))->drain(10))->toBe($expected);
})->with([
    'corrupted entry' => [['{"n":1}', '{broken', '42', '{"n":2}'], [['n' => 1], ['n' => 2]]],
    'false reply' => [false, []],
    'empty list' => [[], []],
]);
