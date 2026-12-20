<?php

declare(strict_types=1);

use Skeylup\OwlogsAgent\Support\Redactor;

it('masks every key the legacy hardcoded lists protected', function (): void {
    $input = [
        // AddLogContext request-input except list
        'password' => 'hunter2',
        'password_confirmation' => 'hunter2',
        'current_password' => 'old',
        // AddLogContext / OwlogsLivewireHook substring patterns
        'client_secret' => 'sk-live',
        'access_token' => 'abc',
        'authorization' => 'Bearer abc',
        'cookie' => 'session=abc',
        'credit_card' => '4242424242424242',
        // AutoLogger model-attribute list
        'secret' => 'abc',
        'token' => 'abc',
        'api_key' => 'abc',
        'remember_token' => 'abc',
        'two_factor_secret' => 'abc',
        'two_factor_recovery_codes' => '["a","b"]',
        // Untouched
        'email' => 'kevin@example.com',
        'name' => 'Kevin',
    ];

    $redacted = (new Redactor)->redact($input);

    $safe = ['email', 'name'];

    foreach ($input as $key => $original) {
        if (in_array($key, $safe, true)) {
            expect($redacted[$key])->toBe($original);
        } else {
            expect($redacted[$key])->toBe('********');
        }
    }
});

it('matches key patterns case-insensitively', function (): void {
    $redacted = (new Redactor)->redact([
        'PASSWORD' => 'x',
        'Api_Key' => 'x',
        'AUTHORIZATION' => 'x',
    ]);

    expect($redacted['PASSWORD'])->toBe('********');
    expect($redacted['Api_Key'])->toBe('********');
    expect($redacted['AUTHORIZATION'])->toBe('********');
});

it('masks nested keys and whole subtrees under a sensitive key', function (): void {
    $redacted = (new Redactor)->redact([
        'user' => [
            'password' => 'hunter2',
            'bio' => 'hello',
        ],
        'oauth_tokens' => ['a', 'b'],
    ]);

    expect($redacted['user']['password'])->toBe('********');
    expect($redacted['user']['bio'])->toBe('hello');
    // A sensitive key masks its whole value, arrays included.
    expect($redacted['oauth_tokens'])->toBe('********');
});

it('leaves non-string, non-array values untouched under safe keys', function (): void {
    $exception = new RuntimeException('boom');

    $redacted = (new Redactor)->redact([
        'count' => 42,
        'ratio' => 0.5,
        'flag' => true,
        'nothing' => null,
        'exception' => $exception,
    ]);

    expect($redacted['count'])->toBe(42);
    expect($redacted['ratio'])->toBe(0.5);
    expect($redacted['flag'])->toBeTrue();
    expect($redacted['nothing'])->toBeNull();
    expect($redacted['exception'])->toBe($exception);
});

it('adds the application key_patterns to the built-in list and recompiles on change', function (): void {
    $redactor = new Redactor;

    expect($redactor->redact(['password' => 'x', 'employee_badge' => 'b'])['employee_badge'])->toBe('b');

    config(['owlogs.redaction.key_patterns' => ['badge']]);

    $redacted = $redactor->redact(['employee_badge' => 'b-1', 'password' => 'still-hidden']);

    expect($redacted['employee_badge'])->toBe('********');
    expect($redacted['password'])->toBe('********');
});

it('keeps working with the eight defaults of a published v1 config', function (): void {
    config(['owlogs.redaction.key_patterns' => ['password', 'secret', 'token', 'key', 'authorization', 'cookie', 'credit_card', 'two_factor']]);

    $redacted = (new Redactor)->redact(['api_key' => 'x', 'creditCardNumber' => '4', 'name' => 'Ada', 'shipping' => 'express']);

    expect($redacted)->toBe(['api_key' => '********', 'creditCardNumber' => '********', 'name' => 'Ada', 'shipping' => 'express']);
});

it('keeps only key_patterns when builtin is off', function (): void {
    config(['owlogs.redaction.builtin' => false, 'owlogs.redaction.key_patterns' => ['ssn']]);

    $redacted = (new Redactor)->redact(['ssn' => '123', 'password' => 'visible', 'pin' => '1234']);

    expect($redacted)->toBe(['ssn' => '********', 'password' => 'visible', 'pin' => '1234']);
});

it('keeps card numbers when values is off', function (): void {
    config(['owlogs.redaction.values' => false]);

    $redacted = (new Redactor)->redact(['note' => 'paid with 4242 4242 4242 4242']);

    expect($redacted['note'])->toBe('paid with 4242 4242 4242 4242');
});

it('masks the value of sensitive query parameters in a uri', function (): void {
    $redactor = new Redactor;

    expect($redactor->redactUri('GET https://app.test/a?page=2&access_token=abc&flag&api%5Fkey=z'))
        ->toBe('GET https://app.test/a?page=2&access_token=********&flag&api%5Fkey=********');
    expect($redactor->redactUri('GET https://app.test/a'))->toBe('GET https://app.test/a');
});

it('keeps scheme, host, port and path of the urls found in a text', function (): void {
    $redactor = new Redactor;

    expect($redactor->redactUrlsIn('failed for https://u:p@app.test:8443/a/b?token=abc#x and "http://other.test/c?k=v"'))
        ->toBe('failed for https://app.test:8443/a/b and "http://other.test/c"')
        ->and($redactor->redactUrlsIn('at https://u:p@ss@app.test/a'))->toBe('at https://app.test/a')
        ->and($redactor->redactUrlsIn('at https://u:pa)ss@app.test/a'))->toBe('at https://app.test/a')
        ->and($redactor->redactUrlsIn('redis://user:pw@cache.test:6379 is down'))->toBe('redis://cache.test:6379 is down')
        ->and($redactor->redactUrlsIn('no url here'))->toBe('no url here');
});

it('masks every key of the contract and keeps the others, and applies its value cases', function (): void {
    $path = __DIR__.'/../../../../crates/owlogs-protocol/contract/redaction.json';
    if (! is_file($path)) {
        $this->markTestSkipped('The contract lives in the owlogs-rust monorepo.');
    }
    $contract = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $redactor = new Redactor;

    expect(Redactor::SUBSTRINGS)->toBe($contract['substrings']);
    expect(Redactor::SEGMENTS)->toBe($contract['segments']);
    expect(Redactor::VALUES)->toBe($contract['values']);
    expect(config('owlogs.redaction.mask'))->toBe($contract['mask']);

    foreach ($contract['cases']['masked'] as $key) {
        expect($redactor->isSensitiveKey($key))->toBeTrue("$key should be masked");
    }
    foreach ($contract['cases']['kept'] as $key) {
        expect($redactor->isSensitiveKey($key))->toBeFalse("$key should be kept");
    }
    foreach ($contract['value_cases'] as $case) {
        expect($redactor->scrub($case['in']))->toBe($case['out'], $case['in']);
        expect($redactor->redact(['note' => $case['in']])['note'])->toBe($case['out']);
    }
});

it('applies value_regexes to string values regardless of key', function (): void {
    config(['owlogs.redaction.value_regexes' => ['/\b\d{16}\b/']]);

    $redacted = (new Redactor)->redact([
        'note' => 'paid with card 4242424242424242 yesterday',
        'amount' => '19.99',
    ]);

    expect($redacted['note'])->toBe('paid with card ******** yesterday');
    expect($redacted['amount'])->toBe('19.99');
});

it('silently skips an invalid value regex', function (): void {
    config(['owlogs.redaction.value_regexes' => ['[not-a-regex', '/\d{16}/']]);

    $redacted = (new Redactor)->redact(['note' => 'card 4242424242424242']);

    expect($redacted['note'])->toBe('card ********');
});

it('uses a custom mask when configured', function (): void {
    config(['owlogs.redaction.mask' => '[redacted]']);

    $redacted = (new Redactor)->redact(['password' => 'hunter2']);

    expect($redacted['password'])->toBe('[redacted]');
});

it('exposes isSensitiveKey for call sites that need a key check', function (): void {
    $redactor = new Redactor;

    expect($redactor->isSensitiveKey('stripe_secret'))->toBeTrue();
    expect($redactor->isSensitiveKey('email'))->toBeFalse();
});

it('splits non-ASCII keys like the Rust agent', function (): void {
    $redactor = new Redactor;

    expect(Redactor::split("user\u{2019}s_pin"))->toBe(['user', 's', 'pin'])
        ->and(Redactor::split("pin\u{00a0}code"))->toBe(['pin', 'code'])
        ->and(Redactor::split('ÉcoleÉlève'))->toBe(['école', 'élève']);

    expect($redactor->isSensitiveKey("user\u{2019}s_pin"))->toBeTrue()
        ->and($redactor->isSensitiveKey("pin\u{00a0}code"))->toBeTrue()
        ->and($redactor->isSensitiveKey('codePinÉlève'))->toBeTrue()
        ->and($redactor->isSensitiveKey('épinglé'))->toBeFalse()
        ->and($redactor->isSensitiveKey('élèveCardNumber'))->toBeTrue()
        ->and($redactor->isSensitiveKey("\xff\xfepin"))->toBeFalse();
});

it('memoizes key decisions and drops the memo when the config changes', function (): void {
    $redactor = new Redactor;

    expect($redactor->isSensitiveKey('internal_ref'))->toBeFalse()
        ->and($redactor->isSensitiveKey('internal_ref'))->toBeFalse();

    config(['owlogs.redaction.key_patterns' => ['internal_ref']]);

    expect($redactor->isSensitiveKey('internal_ref'))->toBeTrue()
        ->and($redactor->isSensitiveKey('internal_ref'))->toBeTrue();

    for ($i = 0; $i < 1200; $i++) {
        expect($redactor->isSensitiveKey('field_'.$i))->toBeFalse();
    }
    expect($redactor->isSensitiveKey('api_token'))->toBeTrue()
        ->and($redactor->isSensitiveKey('shipping'))->toBeFalse()
        ->and($redactor->isSensitiveKey('pin'))->toBeTrue();
});

it('masks a card in the middle of a very long text and leaves the rest alone', function (): void {
    $redactor = new Redactor;
    $filler = str_repeat('lorem ipsum 12345 dolor-sit amet, ', 3000);
    $text = $filler.' card 4242 4242 4242 4242 end '.$filler;

    expect(strlen($text))->toBeGreaterThan(200000)
        ->and($redactor->scrub($text))->toBe($filler.' card ******** end '.$filler);

    $jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.abcdefghijklmnop';
    expect($redactor->scrub($filler.' '.$jwt.' DE89 3704 0044 0532 0130 00 '.$filler))
        ->toBe($filler.' ******** ******** '.$filler);
});

it('is not affected by the process locale', function (): void {
    $previous = setlocale(LC_CTYPE, '0');
    @setlocale(LC_CTYPE, 'fr_FR.ISO-8859-1', 'fr_FR', 'de_DE.ISO-8859-1');

    try {
        $redactor = new Redactor;
        expect($redactor->scrub("x\xe9 4242424242424242"))->toBe("x\xe9 ********")
            ->and($redactor->scrub("4242424242424242\xe9 and 4242424242424242a"))->toBe("********\xe9 and 4242424242424242a");
    } finally {
        setlocale(LC_CTYPE, $previous);
    }
});
