<?php

declare(strict_types=1);

namespace Skeylup\OwlogsAgent\Support;

/**
 * Central PII scrubber shared by every capture point in the agent:
 * request input (AddLogContext), model-change attributes (AutoLogger),
 * Livewire call params (OwlogsLivewireHook), the log context/extra bags
 * (RemoteHandlerV2/V3, right before buffering) and the query string of the uri.
 *
 * The built-in lists are the contract shared by every Owlogs agent. A key is
 * split into lowercase segments (on every non-alphanumeric character and on
 * camelCase). SUBSTRINGS match the key with its separators removed
 * ("credit_card" matches "creditCardNumber"); SEGMENTS match whole segments or
 * a run of consecutive ones ("exp_month" matches "expMonth", "pin" never
 * matches "shipping").
 *
 * Rules come from config('owlogs.redaction'):
 *
 *  - `builtin`: the built-in lists above (default true).
 *  - `key_patterns`: the application's extra patterns, matched like the
 *    built-in substrings. A matching key has its whole value (nested arrays
 *    included) replaced by `mask`.
 *  - `values`: card number (Luhn), IBAN (mod 97) and JWT detectors run on
 *    every other string value (default true).
 *  - `value_regexes`: PCRE patterns applied to every string VALUE.
 *  - `mask`: the replacement string.
 *
 * Octane-safe: the constructor takes no request/config state. Rules are
 * read lazily on first use and recompiled only when the underlying config
 * block actually changes, so the hot ingestion path pays a single array
 * comparison per call instead of a recompile.
 */
class Redactor
{
    private const DEFAULT_MASK = '********';

    private const MEMO_LIMIT = 512;

    /** Bytes of a plain key: lowercase ASCII words joined by single underscores. */
    private const PLAIN_BYTES = 'abcdefghijklmnopqrstuvwxyz0123456789_';

    /** Every byte >= 0x80 (a key holding one takes the Unicode path). */
    private const HIGH_BYTES = "\x80\x81\x82\x83\x84\x85\x86\x87\x88\x89\x8a\x8b\x8c\x8d\x8e\x8f\x90\x91\x92\x93\x94\x95\x96\x97\x98\x99\x9a\x9b\x9c\x9d\x9e\x9f\xa0\xa1\xa2\xa3\xa4\xa5\xa6\xa7\xa8\xa9\xaa\xab\xac\xad\xae\xaf\xb0\xb1\xb2\xb3\xb4\xb5\xb6\xb7\xb8\xb9\xba\xbb\xbc\xbd\xbe\xbf\xc0\xc1\xc2\xc3\xc4\xc5\xc6\xc7\xc8\xc9\xca\xcb\xcc\xcd\xce\xcf\xd0\xd1\xd2\xd3\xd4\xd5\xd6\xd7\xd8\xd9\xda\xdb\xdc\xdd\xde\xdf\xe0\xe1\xe2\xe3\xe4\xe5\xe6\xe7\xe8\xe9\xea\xeb\xec\xed\xee\xef\xf0\xf1\xf2\xf3\xf4\xf5\xf6\xf7\xf8\xf9\xfa\xfb\xfc\xfd\xfe\xff";

    /** Matched in the key with its separators removed. */
    public const SUBSTRINGS = [
        'password',
        'passwd',
        'passphrase',
        'passcode',
        'secret',
        'token',
        'key',
        'authorization',
        'cookie',
        'credential',
        'signature',
        'twofactor',
        'onetimecode',
        'recoverycode',
        'backupcode',
        'verificationcode',
        'securitycode',
        'creditcard',
        'cardnumber',
        'accountnumber',
        'routingnumber',
        'sortcode',
        'bankaccount',
        'socialsecurity',
        'sessionid',
        'sessid',
        'connectionstring',
    ];

    /** Matched as whole segments, or a run of consecutive ones. */
    public const SEGMENTS = [
        'otp',
        'totp',
        'hotp',
        'mfa',
        '2fa',
        'pin',
        'pwd',
        'pw',
        'auth',
        'jwt',
        'bearer',
        'csrf',
        'xsrf',
        'dsn',
        'salt',
        'card',
        'pan',
        'cvc',
        'cvv',
        'cvv2',
        'cvn',
        'csc',
        'last4',
        'last_four',
        'exp_month',
        'exp_year',
        'expiry',
        'expiry_month',
        'expiry_year',
        'expiration_month',
        'expiration_year',
        'pm_type',
        'stripe_id',
        'payment_method',
        'billing_details',
        'billing_address',
        'shipping_details',
        'customer_email',
        'customer_phone',
        'customer_address',
        'customer_name',
        'customer_details',
        'customer_tax_ids',
        'receipt_email',
        'iban',
        'bban',
        'bic',
        'swift',
        'rib',
        'ssn',
        'nir',
        'nif',
        'nino',
        'passport',
        'tax_id',
        'national_id',
        'id_card',
        'id_number',
    ];

    /** Detectors run on string values. */
    public const VALUES = ['card', 'iban', 'jwt'];

    /** @var list<string>|null Built-in substring patterns, compacted, computed once per process. */
    private static ?array $builtinSubstrings = null;

    /** @var list<string>|null Built-in segment patterns wrapped as "_a_b_", computed once per process. */
    private static ?array $builtinSegments = null;

    /** @var array<string, mixed>|null Raw config block the compiled rules were built from. */
    private ?array $lastConfig = null;

    /** @var list<string> Compact lowercase substring patterns (built-in unless disabled, plus extras). */
    private array $substrings = [];

    /** @var list<string> Wrapped segment patterns ("_exp_month_"). */
    private array $segments = [];

    /** @var list<string> Validated PCRE patterns. */
    private array $valueRegexes = [];

    /** @var array<string, true> Single-word segment patterns ("pin"), for an O(1) lookup. */
    private array $singleSegments = [];

    /** @var array<string, bool> Bounded per-instance memo: key => sensitive. */
    private array $memo = [];

    private bool $detectValues = true;

    private string $mask = self::DEFAULT_MASK;

    /**
     * Recursively mask sensitive keys and scrub string values.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public function redact(array $data): array
    {
        $this->syncRules();

        return $this->apply($data);
    }

    /**
     * True when the given key is a sensitive one.
     */
    public function isSensitiveKey(string $key): bool
    {
        $this->syncRules();

        return $this->matchesKeyPattern($key);
    }

    /**
     * Mask the value of every sensitive parameter in the query string of a uri
     * ("GET https://host/a?page=2&access_token=abc" keeps "access_token=********").
     */
    public function redactUri(string $uri): string
    {
        $position = strpos($uri, '?');
        if ($position === false) {
            return $uri;
        }

        $this->syncRules();

        $parts = explode('&', substr($uri, $position + 1));
        foreach ($parts as $index => $part) {
            $equals = strpos($part, '=');
            if ($equals === false) {
                continue;
            }
            $name = substr($part, 0, $equals);
            if ($this->matchesKeyPattern(urldecode($name))) {
                $parts[$index] = $name.'='.$this->mask;
            }
        }

        return substr($uri, 0, $position + 1).implode('&', $parts);
    }

    /**
     * Drop the "user:password@" of every url found in a text, whatever its scheme.
     */
    public function dropUrlCredentials(string $text): string
    {
        return (string) preg_replace('~([a-z][a-z0-9+.\-]{0,20}://)[^\s/?#\'"<>]*@~i', '$1', $text);
    }

    /**
     * Reduce every http(s) url found in a text to scheme, host, port and path:
     * credentials (of a url of any scheme), query string and fragment are
     * dropped, so a message that embeds a url cannot leak a token. Call it
     * before truncating.
     */
    public function redactUrlsIn(string $text): string
    {
        return (string) preg_replace('~(https?://[^\s\'"<>)?#]+)[?#][^\s\'"<>)]*~i', '$1', $this->dropUrlCredentials($text));
    }

    /**
     * Replace card numbers, IBANs and JWTs found in free text by the mask.
     */
    public function scrub(string $text): string
    {
        $this->syncRules();

        return $this->detectValues ? $this->scrubDetectors($text) : $text;
    }

    /**
     * Lowercase segments of a key: split on non-alphanumeric characters and on
     * camelCase ("APIKey" gives api, key; "cvv2" and "last4" stay whole).
     *
     * @return list<string>
     */
    public static function split(string $key): array
    {
        if (strcspn($key, self::HIGH_BYTES) !== strlen($key)) {
            $parts = self::splitUnicode($key);
            if ($parts !== null) {
                return $parts;
            }
        }

        return self::splitAscii($key);
    }

    /**
     * Byte path, exact for pure-ASCII keys (also the fallback for invalid UTF-8).
     *
     * @return list<string>
     */
    private static function splitAscii(string $key): array
    {
        $parts = [];
        $current = '';
        $previous = '';
        $length = strlen($key);

        for ($i = 0; $i < $length; $i++) {
            $char = $key[$i];
            $isUpper = $char >= 'A' && $char <= 'Z';
            $isLower = $char >= 'a' && $char <= 'z';
            $isDigit = $char >= '0' && $char <= '9';

            if (! $isUpper && ! $isLower && ! $isDigit && ord($char) < 128) {
                if ($current !== '') {
                    $parts[] = $current;
                    $current = '';
                }
                $previous = '';

                continue;
            }

            if ($isUpper && $current !== '') {
                $next = $key[$i + 1] ?? '';
                $nextLower = $next >= 'a' && $next <= 'z';
                $previousUpper = $previous >= 'A' && $previous <= 'Z';
                $previousLower = $previous >= 'a' && $previous <= 'z';
                $previousDigit = $previous >= '0' && $previous <= '9';
                if ($previousLower || $previousDigit || ($previousUpper && $nextLower)) {
                    $parts[] = $current;
                    $current = '';
                }
            }

            $current .= $isUpper ? chr(ord($char) + 32) : $char;
            $previous = $char;
        }

        if ($current !== '') {
            $parts[] = $current;
        }

        return $parts;
    }

    /**
     * Unicode path (keys holding a byte >= 0x80), same rules as the Rust agent:
     * letters and numbers are word characters, anything else separates, camelCase
     * boundaries use Unicode upper/lower case. Null when the key is not valid UTF-8.
     *
     * @return list<string>|null
     */
    private static function splitUnicode(string $key): ?array
    {
        $chars = @preg_split('//u', $key, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            return null;
        }

        $parts = [];
        $current = '';
        $count = count($chars);

        for ($i = 0; $i < $count; $i++) {
            $char = $chars[$i];
            if (preg_match('/^[\p{L}\p{N}]$/u', $char) !== 1) {
                if ($current !== '') {
                    $parts[] = $current;
                    $current = '';
                }

                continue;
            }

            if ($current !== '' && preg_match('/^\p{Lu}$/u', $char) === 1) {
                $previous = $chars[$i - 1];
                $nextLower = isset($chars[$i + 1]) && preg_match('/^\p{Ll}$/u', $chars[$i + 1]) === 1;
                if (
                    preg_match('/^[\p{Ll}0-9]$/u', $previous) === 1
                    || (preg_match('/^\p{Lu}$/u', $previous) === 1 && $nextLower)
                ) {
                    $parts[] = $current;
                    $current = '';
                }
            }

            $current .= mb_strtolower($char, 'UTF-8');
        }

        if ($current !== '') {
            $parts[] = $current;
        }

        return $parts;
    }

    private static function compact(string $pattern): string
    {
        return implode('', self::split($pattern));
    }

    /**
     * @param  list<string>  $parts
     */
    private static function wrapped(array $parts): string
    {
        return '_'.implode('_', $parts).'_';
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function apply(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && $this->matchesKeyPattern($key)) {
                $data[$key] = $this->mask;

                continue;
            }

            if (is_array($value)) {
                $data[$key] = $this->apply($value);
            } elseif (is_string($value) && $value !== '') {
                if ($this->detectValues) {
                    $value = $this->scrubDetectors($value);
                }
                if ($this->valueRegexes !== []) {
                    $value = $this->applyValueRegexes($value);
                }
                $data[$key] = $value;
            }
        }

        return $data;
    }

    private function matchesKeyPattern(string $key): bool
    {
        if ($key === '' || ($this->substrings === [] && $this->segments === [])) {
            return false;
        }

        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        $result = $this->computeMatch($key);

        if (count($this->memo) >= self::MEMO_LIMIT) {
            $this->memo = [];
        }
        $this->memo[$key] = $result;

        return $result;
    }

    private function computeMatch(string $key): bool
    {
        if (self::isPlainKey($key)) {
            if (strpos($key, '_') === false) {
                foreach ($this->substrings as $pattern) {
                    if (str_contains($key, $pattern)) {
                        return true;
                    }
                }

                return isset($this->singleSegments[$key]);
            }

            return $this->matches(str_replace('_', '', $key), '_'.$key.'_');
        }

        $parts = self::split($key);

        return $this->matches(implode('', $parts), self::wrapped($parts));
    }

    private function matches(string $compact, string $wrapped): bool
    {
        foreach ($this->substrings as $pattern) {
            if (str_contains($compact, $pattern)) {
                return true;
            }
        }

        foreach ($this->segments as $pattern) {
            if (str_contains($wrapped, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /** Lowercase ASCII words joined by single underscores: split() would give back its words. */
    private static function isPlainKey(string $key): bool
    {
        $length = strlen($key);

        return strspn($key, self::PLAIN_BYTES) === $length
            && $key[0] !== '_'
            && $key[$length - 1] !== '_'
            && strpos($key, '__') === false;
    }

    private function applyValueRegexes(string $value): string
    {
        foreach ($this->valueRegexes as $regex) {
            $replaced = preg_replace($regex, $this->mask, $value);

            if (is_string($replaced)) {
                $value = $replaced;
            }
        }

        return $value;
    }

    private function scrubDetectors(string $text): string
    {
        $length = strlen($text);
        if ($length < 13) {
            return $text;
        }

        $spans = [];
        $this->findCards($text, $length, $spans);
        if ($length >= 15) {
            $this->findIbans($text, $length, $spans);
        }
        if ($length >= 32) {
            $this->findJwts($text, $length, $spans);
        }

        if ($spans === []) {
            return $text;
        }

        usort($spans, static fn (array $a, array $b): int => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);

        $out = '';
        $at = 0;
        foreach ($spans as [$start, $end]) {
            if ($start < $at) {
                continue;
            }
            $out .= substr($text, $at, $start - $at).$this->mask;
            $at = $end;
        }

        return $out.substr($text, $at);
    }

    /**
     * Runs of 13 to 19 digits (single spaces or dashes between them), starting
     * with 2 to 6 and Luhn-valid, not glued to letters or digits.
     *
     * @param  list<array{int, int}>  $spans
     */
    private function findCards(string $text, int $length, array &$spans): void
    {
        $found = @preg_match_all('/(?<![A-Za-z0-9])[0-9](?:[ -]?[0-9])*+/', $text, $matches, PREG_OFFSET_CAPTURE);
        if ($found === false) {
            $this->findCardsLoop($text, $length, $spans);

            return;
        }

        foreach ($matches[0] as [$run, $start]) {
            if (strlen($run) < 13) {
                continue;
            }
            $end = $start + strlen($run);
            $digits = strpbrk($run, ' -') === false ? $run : str_replace([' ', '-'], '', $run);
            $count = strlen($digits);
            if (
                $count >= 13 && $count <= 19
                && ($end >= $length || ! self::isAlnum($text[$end]))
                && $digits[0] >= '2' && $digits[0] <= '6'
                && self::luhn($digits)
            ) {
                $spans[] = [$start, $end];
            }
        }
    }

    /**
     * Byte loop kept as the fallback when PCRE gives up (backtrack or JIT limits).
     *
     * @param  list<array{int, int}>  $spans
     */
    private function findCardsLoop(string $text, int $length, array &$spans): void
    {
        $index = 0;
        while ($index < $length) {
            if (! self::isDigit($text[$index]) || ($index > 0 && self::isAlnum($text[$index - 1]))) {
                $index++;

                continue;
            }

            $start = $index;
            $end = $index;
            $digits = '';
            $cursor = $index;
            while ($cursor < $length) {
                $char = $text[$cursor];
                if (self::isDigit($char)) {
                    $digits .= $char;
                    $cursor++;
                    $end = $cursor;
                } elseif (($char === ' ' || $char === '-') && $cursor + 1 < $length && self::isDigit($text[$cursor + 1])) {
                    $cursor++;
                } else {
                    break;
                }
            }

            $count = strlen($digits);
            if (
                ($end >= $length || ! self::isAlnum($text[$end]))
                && $count >= 13 && $count <= 19
                && $digits[0] >= '2' && $digits[0] <= '6'
                && self::luhn($digits)
            ) {
                $spans[] = [$start, $end];
            }

            $index = max($end, $start + 1);
        }
    }

    /** ASCII letter or digit, whatever the locale. */
    private static function isAlnum(string $char): bool
    {
        $byte = ord($char);

        return ($byte >= 48 && $byte <= 57) || ($byte >= 65 && $byte <= 90) || ($byte >= 97 && $byte <= 122);
    }

    private static function luhn(string $digits): bool
    {
        $sum = 0;
        $position = 0;
        for ($i = strlen($digits) - 1; $i >= 0; $i--, $position++) {
            $digit = ord($digits[$i]) - 48;
            if ($position % 2 === 1) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }
            $sum += $digit;
        }

        return $sum % 10 === 0;
    }

    /**
     * Two capitals, two digits, then capitals and digits (single spaces allowed
     * between groups), 15 to 34 characters, valid under ISO 7064 mod 97.
     *
     * @param  list<array{int, int}>  $spans
     */
    private function findIbans(string $text, int $length, array &$spans): void
    {
        $found = @preg_match_all('/(?<![A-Za-z0-9])[A-Z]{2}[0-9]{2}/', $text, $matches, PREG_OFFSET_CAPTURE);
        if ($found === false) {
            $this->findIbansLoop($text, $length, $spans);

            return;
        }

        $resume = 0;
        foreach ($matches[0] as [, $index]) {
            if ($index < $resume) {
                continue;
            }
            $resume = $this->ibanAt($text, $length, $index, $spans);
        }
    }

    /**
     * @param  list<array{int, int}>  $spans
     */
    private function findIbansLoop(string $text, int $length, array &$spans): void
    {
        $index = 0;
        while ($index + 4 <= $length) {
            $starts = self::isUpper($text[$index]) && self::isUpper($text[$index + 1])
                && self::isDigit($text[$index + 2]) && self::isDigit($text[$index + 3])
                && ($index === 0 || ! self::isAlnum($text[$index - 1]));
            if (! $starts) {
                $index++;

                continue;
            }

            $index = $this->ibanAt($text, $length, $index, $spans);
        }
    }

    /**
     * Try an IBAN starting at `$index` (a valid start). Returns where scanning resumes.
     *
     * @param  list<array{int, int}>  $spans
     */
    private function ibanAt(string $text, int $length, int $index, array &$spans): int
    {
        $compacted = '';
        $cursor = $index;
        $end = $index;
        while ($cursor < $length && strlen($compacted) < 34) {
            $char = $text[$cursor];
            if (self::isUpper($char) || self::isDigit($char)) {
                $compacted .= $char;
                $cursor++;
                $end = $cursor;
            } elseif ($char === ' ' && $cursor + 1 < $length && (self::isUpper($text[$cursor + 1]) || self::isDigit($text[$cursor + 1]))) {
                $cursor++;
            } else {
                break;
            }
        }

        for ($len = strlen($compacted); $len >= 15; $len--) {
            $boundary = self::positionAfter($text, $length, $index, $len);
            if (($boundary >= $length || ! self::isAlnum($text[$boundary])) && self::ibanValid(substr($compacted, 0, $len))) {
                $spans[] = [$index, $boundary];

                return $boundary;
            }
        }

        return max($end, $index + 1);
    }

    private static function isUpper(string $char): bool
    {
        return $char >= 'A' && $char <= 'Z';
    }

    private static function isDigit(string $char): bool
    {
        return $char >= '0' && $char <= '9';
    }

    /** Offset just after the first `$count` letters and digits from `$start` (spaces skipped). */
    private static function positionAfter(string $text, int $length, int $start, int $count): int
    {
        $seen = 0;
        $cursor = $start;
        while ($cursor < $length && $seen < $count) {
            if ($text[$cursor] !== ' ') {
                $seen++;
            }
            $cursor++;
        }

        return $cursor;
    }

    private static function ibanValid(string $iban): bool
    {
        $rotated = substr($iban, 4).substr($iban, 0, 4);
        $remainder = 0;
        $length = strlen($rotated);
        for ($i = 0; $i < $length; $i++) {
            $byte = $rotated[$i];
            if ($byte >= '0' && $byte <= '9') {
                $remainder = ($remainder * 10 + (ord($byte) - 48)) % 97;
            } elseif ($byte >= 'A' && $byte <= 'Z') {
                $remainder = ($remainder * 100 + (ord($byte) - 55)) % 97;
            } else {
                return false;
            }
        }

        return $remainder === 1;
    }

    /**
     * "eyJ" header, payload and signature in base64url, each part at least 10 characters.
     *
     * @param  list<array{int, int}>  $spans
     */
    private function findJwts(string $text, int $length, array &$spans): void
    {
        if (strpos($text, 'eyJ') === false) {
            return;
        }

        $found = @preg_match_all(
            '/(?<![A-Za-z0-9_-])eyJ[A-Za-z0-9_-]{7,}+\.[A-Za-z0-9_-]{10,}+\.[A-Za-z0-9_-]{10,}+/',
            $text,
            $matches,
            PREG_OFFSET_CAPTURE,
        );
        if ($found === false) {
            $this->findJwtsLoop($text, $length, $spans);

            return;
        }

        foreach ($matches[0] as [$token, $start]) {
            $spans[] = [$start, $start + strlen($token)];
        }
    }

    /**
     * @param  list<array{int, int}>  $spans
     */
    private function findJwtsLoop(string $text, int $length, array &$spans): void
    {
        $from = 0;
        while (($start = strpos($text, 'eyJ', $from)) !== false) {
            $from = $start + 3;
            if ($start > 0 && self::isBase64Url($text[$start - 1])) {
                continue;
            }

            $cursor = $start;
            $parts = 0;
            while (true) {
                $partStart = $cursor;
                while ($cursor < $length && self::isBase64Url($text[$cursor])) {
                    $cursor++;
                }
                if ($cursor - $partStart < 10) {
                    break;
                }
                $parts++;
                if ($parts === 3 || ($text[$cursor] ?? '') !== '.') {
                    break;
                }
                $cursor++;
            }

            if ($parts === 3) {
                $spans[] = [$start, $cursor];
                $from = $cursor;
            }
        }
    }

    private static function isBase64Url(string $char): bool
    {
        return self::isAlnum($char) || $char === '-' || $char === '_';
    }

    /**
     * Recompile the rule set when config('owlogs.redaction') changed since
     * the last call. Cheap no-op (one array comparison) otherwise.
     */
    private function syncRules(): void
    {
        $config = (array) config('owlogs.redaction', []);

        if ($this->lastConfig === $config) {
            return;
        }

        $this->lastConfig = $config;
        $this->memo = [];

        $this->substrings = [];
        $this->segments = [];

        if ((bool) ($config['builtin'] ?? true)) {
            self::$builtinSubstrings ??= array_map(self::compact(...), self::SUBSTRINGS);
            self::$builtinSegments ??= array_map(
                static fn (string $pattern): string => self::wrapped(self::split($pattern)),
                self::SEGMENTS,
            );
            $this->substrings = self::$builtinSubstrings;
            $this->segments = self::$builtinSegments;
        }

        foreach ((array) ($config['key_patterns'] ?? []) as $pattern) {
            if (is_string($pattern)) {
                $compact = self::compact($pattern);
                if ($compact !== '') {
                    $this->substrings[] = $compact;
                }
            }
        }
        $this->substrings = array_values(array_unique($this->substrings));

        $this->singleSegments = [];
        foreach ($this->segments as $pattern) {
            $word = substr($pattern, 1, -1);
            if (! str_contains($word, '_')) {
                $this->singleSegments[$word] = true;
            }
        }

        $this->detectValues = (bool) ($config['values'] ?? true);

        $this->valueRegexes = [];
        foreach ((array) ($config['value_regexes'] ?? []) as $regex) {
            // Validate once at compile time so a malformed user regex can
            // never emit warnings (or fail open) on the per-record hot path.
            if (is_string($regex) && $regex !== '' && @preg_match($regex, '') !== false) {
                $this->valueRegexes[] = $regex;
            }
        }

        $mask = $config['mask'] ?? self::DEFAULT_MASK;
        $this->mask = is_string($mask) && $mask !== '' ? $mask : self::DEFAULT_MASK;
    }
}
