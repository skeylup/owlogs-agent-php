<?php

declare(strict_types=1);

/*
 * The ingest contract shared with the Rust server and the Rust client lives in
 * crates/owlogs-protocol/contract of the monorepo. It does not exist in the
 * published copy of this package, so these tests skip there.
 *
 *   limits.json    column sizes and required fields
 *   rows.json      rows the server must accept or refuse
 *   generated/     the batch this agent really ships; rewritten with
 *                  OWLOGS_CONTRACT_WRITE=1 vendor/bin/pest tests/Feature/ContractTest.php
 */

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Skeylup\OwlogsAgent\Jobs\ShipBufferedLogsJob;
use Skeylup\OwlogsAgent\Tests\Support\Context;
use Skeylup\OwlogsAgent\Transport\InMemoryLogBufferStore;

const CONTRACT_DIR = __DIR__.'/../../../../crates/owlogs-protocol/contract';

function contractFile(string $name): array
{
    return json_decode((string) file_get_contents(CONTRACT_DIR.'/'.$name), true, flags: JSON_THROW_ON_ERROR);
}

/** The rows the agent ships for a representative set of log calls, as the server receives them. */
function shippedRows(): array
{
    Bus::fake();
    Context::flush();
    Http::fake(['*' => Http::response('', 202)]);
    config([
        'owlogs.api_key' => 'test-key',
        'owlogs.transport.compression' => false,
        'owlogs.transport.ship.batch_count' => 500,
    ]);

    $store = new InMemoryLogBufferStore;
    $handler = makeRemoteHandler(store: $store);
    $at = new DateTimeImmutable('2026-12-13 10:00:00.250', new DateTimeZone('UTC'));

    $handler->handle(makeLogRecord('User alice@example.com logged in', lvl('Info'), ['user' => 42], [], 'owlogs', $at));
    $handler->handle(makeLogRecord('Plain debug', lvl('Debug'), [], [], 'owlogs', $at));
    $handler->handle(makeLogRecord('Boom', lvl('Error'), ['exception' => new RuntimeException('Boom')], [], 'owlogs', $at));
    $handler->handle(withExtra(makeLogRecord('Oversized caller', lvl('Warning'), [], [], 'owlogs', $at), [
        'caller_file' => '/'.str_repeat('a', 700).'.php',
        'caller_line' => 12,
        'caller_method' => str_repeat('m', 400),
    ]));
    $handler->handle(makeLogRecord('Café résumé 日本語', lvl('Notice'), [], [], 'owlogs', $at));
    $handler->flush(true);

    (new ShipBufferedLogsJob)->handle($store);

    $sent = Http::recorded();
    expect($sent)->toHaveCount(1);
    /** @var Request $request */
    $request = $sent[0][0];

    return json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR)['logs'];
}

/** key => JSON type for each row: the part of a row that must not drift without the contract noticing. */
function rowShapes(array $rows): array
{
    return array_map(function (array $row): array {
        $shape = array_map(fn ($value) => get_debug_type($value), $row);
        ksort($shape);

        return $shape;
    }, $rows);
}

beforeEach(function (): void {
    if (! is_dir(CONTRACT_DIR)) {
        $this->markTestSkipped('The contract lives in the owlogs-rust monorepo.');
    }
});

it('ships rows that carry every required field and fit every column of the contract', function (): void {
    $limits = contractFile('limits.json');
    $rows = shippedRows();

    expect($rows)->not->toBeEmpty()->and(count($rows))->toBeLessThanOrEqual($limits['max_logs_per_request']);

    foreach ($rows as $index => $row) {
        foreach ($limits['required_fields'] as $field) {
            expect($row[$field] ?? '')->not->toBe('', "row $index lacks $field");
        }
        foreach ($limits['text_columns'] as $column => $max) {
            if (isset($row[$column])) {
                expect(strlen((string) $row[$column]))->toBeLessThanOrEqual($max, "row $index: $column is longer than $max");
            }
        }
        expect($row['logged_at'])->toMatch('/^\d{4}-\d{2}-\d{2}/');
    }
});

it('ships a batch whose shape matches the one recorded in the contract', function (): void {
    $rows = shippedRows();
    $path = CONTRACT_DIR.'/generated/php-agent.json';

    if (getenv('OWLOGS_CONTRACT_WRITE') === '1') {
        $json = json_encode(['logs' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // The file is published: keep the paths of this machine out of it.
        file_put_contents($path, str_replace([dirname(__DIR__, 4), getenv('HOME') ?: dirname(__DIR__, 4)], '/srv/app', $json)."\n");
    }

    expect(rowShapes($rows))->toBe(rowShapes(contractFile('generated/php-agent.json')['logs']));
});

it('keeps the contract valid rows consistent with its required fields', function (): void {
    $required = contractFile('limits.json')['required_fields'];

    foreach (contractFile('rows.json') as $case) {
        $hasRequired = collect($required)->every(fn (string $field) => trim((string) ($case['row'][$field] ?? '')) !== '');

        if ($case['valid']) {
            expect($hasRequired)->toBeTrue($case['name']);
        }
    }
});
