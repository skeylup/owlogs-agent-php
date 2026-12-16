<?php

declare(strict_types=1);

use Skeylup\OwlogsAgent\Transport\FileLogBufferStore;

beforeEach(function (): void {
    $this->path = sys_get_temp_dir().'/owlogs-test-'.uniqid().'/buffer.jsonl';
});

afterEach(function (): void {
    if (is_file($this->path)) {
        @unlink($this->path);
    }
    $dir = dirname($this->path);
    if (is_dir($dir)) {
        @rmdir($dir);
    }
});

it('appends and drains rows in FIFO order', function (): void {
    $store = new FileLogBufferStore($this->path);

    $store->append([
        ['message' => 'a'],
        ['message' => 'b'],
        ['message' => 'c'],
    ]);

    expect($store->size())->toBe(3);

    $drained = $store->drain(10);

    expect($drained)->toBe([
        ['message' => 'a'],
        ['message' => 'b'],
        ['message' => 'c'],
    ]);
    expect($store->size())->toBe(0);
});

it('drains only up to the limit and leaves the remainder', function (): void {
    $store = new FileLogBufferStore($this->path);

    $store->append([
        ['message' => 'a'],
        ['message' => 'b'],
        ['message' => 'c'],
        ['message' => 'd'],
        ['message' => 'e'],
    ]);

    $drained = $store->drain(2);

    expect($drained)->toBe([
        ['message' => 'a'],
        ['message' => 'b'],
    ]);
    expect($store->size())->toBe(3);

    $next = $store->drain(10);
    expect($next)->toBe([
        ['message' => 'c'],
        ['message' => 'd'],
        ['message' => 'e'],
    ]);
    expect($store->size())->toBe(0);
});

it('is a no-op when the file does not exist', function (): void {
    $store = new FileLogBufferStore($this->path);

    expect($store->size())->toBe(0);
    expect($store->drain(10))->toBe([]);
});

it('handles interleaved append and drain', function (): void {
    $store = new FileLogBufferStore($this->path);

    $store->append([['n' => 1], ['n' => 2]]);
    $store->drain(1);                              // drains n=1
    $store->append([['n' => 3]]);
    $drained = $store->drain(10);

    expect($drained)->toBe([['n' => 2], ['n' => 3]]);
});

it('creates the containing directory if missing', function (): void {
    $store = new FileLogBufferStore($this->path);
    $store->append([['x' => 1]]);

    expect(is_file($this->path))->toBeTrue();
    expect($store->size())->toBe(1);
});

/** Permission tests are meaningless for root, which ignores file modes. */
function runsAsRoot(): bool
{
    return function_exists('posix_geteuid') && posix_geteuid() === 0;
}

it('keeps only the newest rows when max_rows is set', function (): void {
    config(['owlogs.transport.buffer.max_rows' => 3]);
    $store = new FileLogBufferStore($this->path);

    $store->append([['n' => 1], ['n' => 2]]);
    $store->append([['n' => 3], ['n' => 4], ['n' => 5]]);

    expect($store->size())->toBe(3)
        ->and($store->drain(10))->toBe([['n' => 3], ['n' => 4], ['n' => 5]]);
});

it('skips a row that cannot be encoded and keeps the others', function (int $maxRows): void {
    config(['owlogs.transport.buffer.max_rows' => $maxRows]);
    $store = new FileLogBufferStore($this->path);

    $store->append([['n' => 1], ['n' => INF], ['n' => 3]]);

    expect($store->drain(10))->toBe([['n' => 1], ['n' => 3]]);
})->with(['unbounded' => 0, 'bounded' => 10]);

it('keeps a row holding invalid UTF-8', function (int $maxRows): void {
    config(['owlogs.transport.buffer.max_rows' => $maxRows]);
    $store = new FileLogBufferStore($this->path);

    $store->append([['message' => "binary \xB1\x31"]]);

    expect($store->drain(10))->toBe([['message' => "binary \u{FFFD}1"]]);
})->with(['unbounded' => 0, 'bounded' => 10]);

it('leaves the file empty when a bounded append has nothing encodable', function (): void {
    config(['owlogs.transport.buffer.max_rows' => 5]);
    $store = new FileLogBufferStore($this->path);

    $store->append([['n' => NAN]]);

    expect($store->size())->toBe(0)
        ->and(file_get_contents($this->path))->toBe('');
});

it('skips corrupted and blank lines when reading a damaged buffer file', function (): void {
    mkdir(dirname($this->path), 0755, true);
    file_put_contents($this->path, "{\"n\":1}\n\n{truncated\n\"scalar\"\n\x00\xff\n{\"n\":2}\n");

    $store = new FileLogBufferStore($this->path);

    expect($store->drain(100))->toBe([['n' => 1], ['n' => 2]])
        ->and($store->size())->toBe(0);
});

it('returns nothing for a file holding only blank lines, or a non-positive limit', function (): void {
    mkdir(dirname($this->path), 0755, true);
    file_put_contents($this->path, "\n\n");
    $store = new FileLogBufferStore($this->path);

    expect($store->drain(10))->toBe([])
        ->and($store->drain(0))->toBe([]);
});

it('ignores an empty append without creating the file', function (): void {
    (new FileLogBufferStore($this->path))->append([]);

    expect(is_file($this->path))->toBeFalse();
});

it('clear() empties the file and is a no-op without one', function (): void {
    $store = new FileLogBufferStore($this->path);
    $store->clear();
    expect(is_file($this->path))->toBeFalse();

    $store->append([['n' => 1]]);
    $store->clear();

    expect($store->size())->toBe(0);
});

it('never fails when the buffer file cannot be read or written', function (int $maxRows): void {
    config(['owlogs.transport.buffer.max_rows' => $maxRows]);
    $store = new FileLogBufferStore($this->path);
    $store->append([['n' => 1]]);
    chmod($this->path, 0000);

    $store->append([['n' => 2]]);
    expect($store->drain(10))->toBe([])
        ->and($store->size())->toBe(0);
    $store->clear();

    chmod($this->path, 0644);
    expect($store->drain(10))->toBe([['n' => 1]]);
})->with(['unbounded' => 0, 'bounded' => 10])->skip(runsAsRoot(), 'root ignores file modes');

it('never fails when the buffer directory cannot be created', function (): void {
    $blocker = sys_get_temp_dir().'/owlogs-blocker-'.uniqid();
    file_put_contents($blocker, 'not a directory');
    $store = new FileLogBufferStore($blocker.'/sub/buffer.jsonl');

    $store->append([['n' => 1]]);

    expect($store->size())->toBe(0)
        ->and($store->drain(10))->toBe([]);

    unlink($blocker);
});
