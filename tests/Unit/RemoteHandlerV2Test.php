<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Skeylup\OwlogsAgent\Handlers\RemoteHandlerV2;
use Skeylup\OwlogsAgent\Handlers\RemoteLogChannel;
use Skeylup\OwlogsAgent\Transport\InMemoryLogBufferStore;

/*
 * Monolog 2 only (Laravel 8 and early 9): the class cannot even be loaded on
 * Monolog 3, whose write() takes a LogRecord.
 */
beforeEach(function (): void {
    if (monolog3()) {
        $this->markTestSkipped('Monolog 2 handler.');
    }
    Bus::fake();
    $this->store = new InMemoryLogBufferStore;
});

it('is the handler the log channel picks on Monolog 2', function (): void {
    $logger = (new RemoteLogChannel)(['level' => 'warning']);
    $handler = $logger->getHandlers()[0];

    expect($handler)->toBeInstanceOf(RemoteHandlerV2::class)
        ->and($handler->isHandling(['level' => lvl('Info')]))->toBeFalse()
        ->and($handler->isHandling(['level' => lvl('Error')]))->toBeTrue();
});

it('turns an array record into a redacted row, shipped on close()', function (): void {
    $handler = new RemoteHandlerV2(store: $this->store);

    $handler->handle(makeLogRecord('hello', lvl('Error'), ['password' => 'hunter2'], ['api_token' => 'abc'], 'billing'));
    $handler->close();

    $row = $this->store->drain(10)[0];

    expect($row['message'])->toBe('hello')
        ->and($row['channel'])->toBe('billing')
        ->and($row['level'])->toBe(400)
        ->and($row['level_name'])->toBe('ERROR')
        ->and($row['context'])->not->toContain('hunter2')
        ->and($row['extra'])->not->toContain('abc');
});

it('drops sampled-out records before buffering them', function (): void {
    config(['owlogs.sampling.levels.info' => 0.0]);
    $handler = new RemoteHandlerV2(store: $this->store);

    $handler->handle(makeLogRecord('sampled out'));

    expect($handler->bufferCount())->toBe(0);
});

it('survives a partial record', function (): void {
    $handler = new RemoteHandlerV2(store: $this->store);

    (new ReflectionMethod($handler, 'write'))->invoke($handler, ['datetime' => null, 'context' => 'oops']);
    $handler->flush();

    $row = $this->store->drain(10)[0];

    expect($row['level_name'])->toBe('INFO')
        ->and($row['channel'])->toBe('app')
        ->and($row['context'])->toBeNull()
        ->and($row['logged_at'])->toBeString();
});
