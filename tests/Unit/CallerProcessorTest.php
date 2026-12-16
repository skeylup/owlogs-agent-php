<?php

declare(strict_types=1);

use Skeylup\OwlogsAgent\Processors\CallerProcessor;

beforeEach(function (): void {
    app()->setBasePath(__DIR__);
    // In an application the agent sits under /vendor/; here its sources do not.
    config(['owlogs.caller.ignore_paths' => ['/vendor/', dirname(__DIR__, 2).'/src/']]);
});

class CallerProcessorProbe
{
    public function record(mixed $record): mixed
    {
        return (new CallerProcessor)($record);
    }

    public function __invoke(mixed $record): mixed
    {
        return (new CallerProcessor)($record);
    }
}

it('adds the file, line and Class@method of the caller, keeping the existing extra', function (): void {
    $record = (new CallerProcessorProbe)->record(makeLogRecord(extra: ['kept' => true]));
    $extra = $record['extra'];

    expect($extra['kept'])->toBeTrue()
        ->and($extra['caller_file'])->toBe('CallerProcessorTest.php')
        ->and($extra['caller_line'])->toBeInt()
        ->and($extra['caller_method'])->toBe('CallerProcessorProbe@record');
});

it('mutates plain array records (Monolog 2)', function (): void {
    $record = (new CallerProcessorProbe)->record(['message' => 'x']);

    expect($record['message'])->toBe('x')
        ->and($record['extra']['caller_method'])->toBe('CallerProcessorProbe@record');
});

it('reports no method for an invokable class', function (): void {
    $record = (new CallerProcessorProbe)(makeLogRecord());

    expect($record['extra']['caller_method'])->toBeNull();
});

it('keeps the full path of a caller outside the application', function (): void {
    app()->setBasePath('/nonexistent-app');

    expect((new CallerProcessorProbe)->record(makeLogRecord())['extra']['caller_file'])->toBe(__FILE__);
});

it('leaves the record untouched when every frame is ignored', function (): void {
    config(['owlogs.caller.ignore_paths' => ['/']]);
    $record = makeLogRecord(extra: ['kept' => true]);

    expect((new CallerProcessorProbe)->record($record)['extra'])->toBe(['kept' => true]);
});
