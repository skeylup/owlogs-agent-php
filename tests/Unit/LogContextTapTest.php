<?php

declare(strict_types=1);

use Illuminate\Log\Logger;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\TestHandler;
use Skeylup\OwlogsAgent\LogContextTap;

/** @return array{0: Logger, 1: TestHandler} */
function tappedLogger(): array
{
    $handler = new TestHandler;
    $logger = new Logger(new Monolog\Logger('tap', [$handler]));
    (new LogContextTap)($logger);

    return [$logger, $handler];
}

it('adds the caller and formats as single-line JSON by default', function (): void {
    [$logger, $handler] = tappedLogger();

    $logger->info('tapped');
    $record = $handler->getRecords()[0];

    expect($handler->getFormatter())->toBeInstanceOf(JsonFormatter::class)
        ->and(array_keys($record['extra']))->toBe(['caller_file', 'caller_line', 'caller_method'])
        ->and(json_decode($record['formatted'], true)['message'])->toBe('tapped')
        ->and(substr_count(trim($record['formatted']), "\n"))->toBe(0);
});

it('uses a line format when JSON is off', function (): void {
    config(['owlogs.json.enabled' => false]);
    [$logger, $handler] = tappedLogger();

    $logger->warning('plain', ['id' => 7]);

    expect($handler->getFormatter())->toBeInstanceOf(LineFormatter::class)
        ->and($handler->getRecords()[0]['formatted'])->toContain('tap.WARNING: plain {"id":7}');
});

it('adds no caller when the caller processor is off', function (): void {
    config(['owlogs.caller.enabled' => false]);
    [$logger, $handler] = tappedLogger();

    $logger->info('no caller');

    expect($handler->getRecords()[0]['extra'])->toBe([]);
});

it('leaves the channel untouched when the agent is disabled', function (): void {
    config(['owlogs.enabled' => false, 'owlogs.json.enabled' => true]);
    [$logger, $handler] = tappedLogger();

    $logger->info('untouched');

    expect($handler->getFormatter())->toBeInstanceOf(LineFormatter::class)
        ->and($handler->getRecords()[0]['extra'])->toBe([]);
});
