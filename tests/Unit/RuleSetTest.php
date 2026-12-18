<?php

declare(strict_types=1);

/*
 * The interception rules shared with the Rust server, the Rust client and the
 * Go agent: crates/owlogs-protocol/contract/rules.json holds the cases every
 * implementation must give the same result on. It does not exist in the
 * published copy of this package, so the contract test skips there.
 */

use Skeylup\OwlogsAgent\Support\RuleSet;

const INTERCEPTION_CONTRACT_FILE = __DIR__.'/../../../../crates/owlogs-protocol/contract/rules.json';

/** @return array<string, array{0: array<string, mixed>|null}> */
function interceptionContractCases(): array
{
    if (! is_file(INTERCEPTION_CONTRACT_FILE)) {
        return ['the contract file is missing' => [null]];
    }

    $contract = json_decode((string) file_get_contents(INTERCEPTION_CONTRACT_FILE), true, flags: JSON_THROW_ON_ERROR);

    $cases = [];
    foreach ($contract['cases'] as $case) {
        $cases[$case['name']] = [$case];
    }

    return $cases;
}

it('gives the result the contract expects', function (?array $case): void {
    if ($case === null) {
        $this->markTestSkipped('The interception contract (crates/owlogs-protocol/contract/rules.json) lives in the owlogs-rust monorepo.');
    }

    // Both sides decoded the same way: an empty `{}` and an empty `[]` are both `[]`.
    expect(RuleSet::fromWire($case['rules'])->apply($case['row']))->toBe($case['expected']);
})->with(fn () => interceptionContractCases());

it('leaves a row alone without rules', function (): void {
    $row = ['message' => 'x', 'ip' => '203.0.113.24', 'context' => '{"email":"a@x.io"}'];

    expect(RuleSet::none()->apply($row))->toBe($row)
        ->and(RuleSet::fromWire([])->isEmpty())->toBeTrue()
        ->and(RuleSet::fromWire([['target' => 'context', 'path' => 'a', 'action' => 'hash']])->isEmpty())->toBeTrue();
});

it('reads the JSON text of a column, as buffered rows hold it, and writes it back only when it changed', function (): void {
    $untouched = '{"a":  1,  "email":"b@y.io"}';
    $row = [
        'context' => '{"user":{"email":"a@x.io","name":"Ada"},"n":1}',
        'extra' => $untouched,
        'measures' => '[{"name":"request","ms":12}]',
        'breadcrumbs' => null,
        'job_props' => '{"empty":{}}',
    ];

    $rules = RuleSet::fromWire([
        ['target' => 'context', 'path' => 'user.email', 'action' => 'partial'],
        ['target' => 'context', 'path' => 'n', 'action' => 'drop'],
        ['target' => 'measures', 'path' => 'name', 'action' => 'mask'],
        ['target' => 'job_props', 'path' => 'nothing', 'action' => 'mask'],
    ]);
    $out = $rules->apply($row);

    expect($out['context'])->toBe('{"user":{"email":"***@x.io","name":"Ada"}}')
        ->and($out['measures'])->toBe('[{"name":"********","ms":12}]')
        // A column no rule changed keeps its bytes (its `{}` stays an object).
        ->and($out['job_props'])->toBe('{"empty":{}}')
        ->and($out['breadcrumbs'])->toBeNull();

    $other = RuleSet::fromWire([['target' => 'context', 'path' => 'user.email', 'action' => 'mask']])->apply($row);
    expect($other['extra'])->toBe($untouched);
});

it('leaves a column that is not JSON as it is', function (): void {
    $row = ['request_input' => '{"password":"hunter2","note":"cut short', 'context' => 'plain text'];

    $out = RuleSet::fromWire([['target' => 'json', 'path' => '**.password', 'action' => 'mask']])->apply($row);

    expect($out)->toBe($row);
});

it('hides the user id, and extra.user.id when extra is JSON text', function (): void {
    $row = ['user_id' => 42, 'extra' => '{"user":{"id":42,"name":"Ada"},"id":7}'];

    $out = RuleSet::fromWire([['target' => 'user_id', 'path' => null, 'action' => 'mask']])->apply($row);

    expect($out['user_id'])->toBe('********')
        ->and($out['extra'])->toBe('{"user":{"id":"********","name":"Ada"},"id":7}');

    $dropped = RuleSet::fromWire([['target' => 'user_id', 'path' => null, 'action' => 'drop']])->apply($row);
    expect($dropped['user_id'])->toBeNull()
        ->and($dropped['extra'])->toBe('{"user":{"name":"Ada"},"id":7}');
});

it('does not create the fields a rule names', function (): void {
    $rules = RuleSet::fromWire([
        ['target' => 'ip', 'path' => null, 'action' => 'drop'],
        ['target' => 'user_agent', 'path' => null, 'action' => 'mask'],
        ['target' => 'user_id', 'path' => null, 'action' => 'mask'],
        ['target' => 'uri', 'path' => 'token', 'action' => 'mask'],
        ['target' => 'extra', 'path' => 'a', 'action' => 'mask'],
    ]);

    expect($rules->apply(['message' => 'x']))->toBe(['message' => 'x'])
        ->and($rules->apply(['ip' => null, 'uri' => null, 'user_id' => null]))->toBe(['ip' => null, 'uri' => null, 'user_id' => null]);
});

it('keeps the arrays it crosses lists when it drops from them', function (): void {
    $row = ['context' => ['list' => ['a', ['x' => 1], 'b', ['y' => 2]]]];

    $out = RuleSet::fromWire([['target' => 'context', 'path' => 'list.*', 'action' => 'drop']])->apply($row);

    expect($out['context']['list'])->toBe([[], []])
        ->and(array_is_list($out['context']['list']))->toBeTrue();
});

it('rewrites a uri whose parameters are not plain', function (): void {
    $rules = RuleSet::fromWire([
        ['target' => 'uri', 'path' => 'Password', 'action' => 'mask'],
        ['target' => 'uri', 'path' => 'email', 'action' => 'partial'],
        ['target' => 'uri', 'path' => 'phone', 'action' => 'drop'],
    ]);

    // A name is read decoded (`pass%77ord` is `password`), a value is read decoded and written encoded.
    $out = $rules->apply(['uri' => '/p?pass%77ord=a&email=ada%2Bx%40example.com&phone=1&q=%E2%82%AC#top']);

    expect($out['uri'])->toBe('/p?pass%77ord=********&email=***@example.com&q=%E2%82%AC#top');
});

it('treats an unparsable path as no rule', function (string $path): void {
    expect(RuleSet::fromWire([['target' => 'context', 'path' => $path, 'action' => 'mask']])->isEmpty())->toBeTrue();
})->with(['empty' => [''], 'blank' => ['  '], 'two dots' => ['a..b'], 'trailing deep' => ['a.**'], 'two deeps' => ['**.a.**'], 'partial star' => ['a.b*'], 'too long' => [str_repeat('a', 256)]]);
