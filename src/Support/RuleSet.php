<?php

declare(strict_types=1);

namespace Skeylup\OwlogsAgent\Support;

/**
 * The interception rules of a workspace, compiled and ready to apply to the
 * rows the agent is about to send: which value (a JSON path in a column, a
 * query parameter of `uri`, or a fixed field such as `ip`) is dropped, masked
 * or partly kept before it leaves the customer's server.
 *
 * A PHP port of the Rust reference (owlogs-protocol, rules module): the cases
 * of crates/owlogs-protocol/contract/rules.json must give the same result here.
 *
 *  - A rule is `{target, path, action}`. `target` is `json` (the six JSON
 *    columns, not the uri), one column, `uri` (a query parameter), `ip`,
 *    `user_id` or `user_agent`. `action` is `drop`, `mask`, `partial` or
 *    `hash`. A rule that does not parse is skipped, never fatal.
 *  - `hash` rules are left out: an agent never holds the key, and masking
 *    would destroy the value before the server can pseudonymise it.
 *  - A path is keys separated by dots, compared without case. `*` is any key
 *    of one level, `**` zero or more levels (once per path, never last).
 *    Arrays are crossed without a step; a last `*` on an array reaches its
 *    plain values. A rule on a key hides the whole subtree under it.
 *  - `partial` keeps `***@domain` of an email, the network of an IP, the two
 *    ends of any other text (up to 6 characters: everything is hidden). A
 *    value already hidden (`********`, `h:` and 32 hex) is left as it is.
 *
 * Rows are PHP arrays; the JSON columns may hold arrays or, as the buffered
 * rows do, their JSON text. A JSON object and a JSON array are told apart by
 * their keys (a list holds 0..n-1), so an empty `{}` reads as an empty array.
 */
final class RuleSet
{
    public const MASK = '********';

    /** The longest path a rule may hold, in characters. */
    private const MAX_PATH_LEN = 255;

    private const TARGETS = ['json', 'context', 'extra', 'request_input', 'job_props', 'measures', 'breadcrumbs', 'uri', 'ip', 'user_id', 'user_agent'];

    private const ACTIONS = ['drop', 'mask', 'hash', 'partial'];

    private const JSON_COLUMNS = ['context', 'extra', 'request_input', 'job_props', 'measures', 'breadcrumbs'];

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;

    /** @var list<array{target: string, path: list<string>, action: string}> */
    private array $rules;

    /** @var list<string> the JSON columns some rule can reach */
    private array $columns = [];

    /**
     * @param  list<array{target: string, path: list<string>, action: string}>  $rules
     */
    private function __construct(array $rules)
    {
        $this->rules = $rules;

        foreach ($rules as $rule) {
            $reached = match ($rule['target']) {
                'json' => self::JSON_COLUMNS,
                'user_id' => ['extra'],
                'uri', 'ip', 'user_agent' => [],
                default => [$rule['target']],
            };
            $this->columns = array_values(array_unique([...$this->columns, ...$reached]));
        }
    }

    public static function none(): self
    {
        return new self([]);
    }

    /**
     * Compiles the rules as the server sends them (`{target, path, action}`).
     * Whatever does not parse is skipped, and so are the `hash` rules.
     *
     * @param  array<int|string, mixed>  $wire
     */
    public static function fromWire(array $wire): self
    {
        $rules = [];

        foreach ($wire as $rule) {
            if (! is_array($rule)) {
                continue;
            }

            $compiled = self::compile($rule['target'] ?? null, $rule['path'] ?? null, $rule['action'] ?? null);
            if ($compiled !== null && $compiled['action'] !== 'hash') {
                $rules[] = $compiled;
            }
        }

        return new self($rules);
    }

    public function isEmpty(): bool
    {
        return $this->rules === [];
    }

    /**
     * `null` for a rule that does not parse.
     *
     * @return array{target: string, path: list<string>, action: string}|null
     */
    private static function compile(mixed $target, mixed $path, mixed $action): ?array
    {
        if (! is_string($target) || ! in_array($target, self::TARGETS, true)) {
            return null;
        }
        if (! is_string($action) || ! in_array($action, self::ACTIONS, true)) {
            return null;
        }

        $segments = [];
        if (! in_array($target, ['ip', 'user_id', 'user_agent'], true)) {
            $segments = is_string($path) ? self::parsePath($path) : null;
            if ($segments === null) {
                return null;
            }
        }

        return ['target' => $target, 'path' => $segments, 'action' => $action];
    }

    /**
     * `user.email`, `*.email`, `**.password`, `items.*.iban`: lowercase keys,
     * `*` and `**` kept as they are (a key never holds a `*`).
     *
     * @return list<string>|null null when the path is not valid
     */
    private static function parsePath(string $path): ?array
    {
        $path = self::trim($path);
        if ($path === null || $path === '' || mb_strlen($path, 'UTF-8') > self::MAX_PATH_LEN) {
            return null;
        }

        $segments = [];
        foreach (explode('.', $path) as $part) {
            $part = self::trim($part);
            if ($part === null || $part === '' || ($part !== '*' && $part !== '**' && str_contains($part, '*'))) {
                return null;
            }
            $segments[] = $part === '*' || $part === '**' ? $part : mb_strtolower($part, 'UTF-8');
        }

        // Each `**` multiplies the walk by the depth of the document: one keeps it linear.
        if (end($segments) === '**' || count(array_keys($segments, '**', true)) > 1) {
            return null;
        }

        return $segments;
    }

    /** Trims Unicode whitespace; null for a text that is not UTF-8. */
    private static function trim(string $text): ?string
    {
        return preg_replace('/\A[\s\p{Z}\x{0085}]+|[\s\p{Z}\x{0085}]+\z/u', '', $text);
    }

    /**
     * Applies every rule, in order, to a row. The row is returned as it came
     * when no rule reaches it.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function apply(array $row): array
    {
        if ($this->rules === []) {
            return $row;
        }

        // The JSON text of a column is read once for all the rules, and written
        // back only when a rule changed it (the bytes of the others stay as they are).
        $texts = [];
        $decoded = [];
        foreach ($this->columns as $column) {
            $text = $row[$column] ?? null;
            if (! is_string($text)) {
                continue;
            }
            $value = json_decode($text, true);
            if (is_array($value)) {
                $texts[$column] = $text;
                $decoded[$column] = $value;
                $row[$column] = $value;
            }
        }

        foreach ($this->rules as $rule) {
            $this->applyRule($rule, $row);
        }

        foreach ($texts as $column => $text) {
            if ($row[$column] === $decoded[$column]) {
                $row[$column] = $text;

                continue;
            }
            $encoded = json_encode($row[$column], self::JSON_FLAGS);
            $row[$column] = $encoded === false ? null : $encoded;
        }

        return $row;
    }

    /**
     * @param  array{target: string, path: list<string>, action: string}  $rule
     * @param  array<string, mixed>  $row
     */
    private function applyRule(array $rule, array &$row): void
    {
        $action = $rule['action'];

        switch ($rule['target']) {
            case 'json':
                foreach (self::JSON_COLUMNS as $column) {
                    if (isset($row[$column]) && is_array($row[$column])) {
                        self::applyPath($row[$column], $rule['path'], 0, $action);
                    }
                }

                return;

            case 'uri':
                if (isset($row['uri']) && is_string($row['uri'])) {
                    $row['uri'] = self::rewriteQuery($row['uri'], static function (string $name, string $value) use ($rule): string|false|null {
                        if (! self::namesParameter($rule['path'], $name)) {
                            return null;
                        }
                        $new = self::change($rule['action'], self::decoded($value));

                        return $new === null ? false : self::encoded((string) $new);
                    }) ?? $row['uri'];
                }

                return;

            case 'ip':
                if (isset($row['ip'])) {
                    $ip = $row['ip'];
                    $row['ip'] = $action === 'partial' && is_string($ip) && ! self::isHidden($ip)
                        ? self::truncateIp($ip)
                        : self::change($action, $ip);
                }

                return;

            case 'user_id':
                if (isset($row['user_id'])) {
                    $row['user_id'] = self::change($action, $row['user_id']);
                }
                // `extra.user.id` is where agents send it when their middleware ran too early:
                // the same identifier, hidden the same way.
                if (isset($row['extra']) && is_array($row['extra']) && isset($row['extra']['user'])
                    && is_array($row['extra']['user']) && ! array_is_list($row['extra']['user'])) {
                    self::applyToEntries($row['extra']['user'], 'id', $action);
                }

                return;

            case 'user_agent':
                if (isset($row['user_agent'])) {
                    $row['user_agent'] = self::change($action, $row['user_agent']);
                }

                return;

            default:
                // One column.
                $column = $rule['target'];
                if (isset($row[$column]) && is_array($row[$column])) {
                    self::applyPath($row[$column], $rule['path'], 0, $action);
                }
        }
    }

    /**
     * Walks `$path` from `$value`, from the step `$at`: arrays are crossed
     * without a step, and a last `*` on an array reaches its plain values too
     * (`emails.*` on `["a@x.io", "b@y.io"]`).
     *
     * @param  list<string>  $path
     */
    private static function applyPath(mixed &$value, array $path, int $at, string $action): void
    {
        if (! is_array($value)) {
            return;
        }

        $first = $path[$at];
        $isLast = $at === count($path) - 1;

        if (array_is_list($value)) {
            if ($first === '*' && $isLast) {
                self::applyToItems($value, $path, $at, $action);

                return;
            }
            foreach ($value as &$item) {
                self::applyPath($item, $path, $at, $action);
            }
            unset($item);

            return;
        }

        if ($first === '**') {
            // Zero or more levels: the rest here, and the whole path in every child. A path
            // holds one `**` at most, so each value is reached once.
            self::applyPath($value, $path, $at + 1, $action);
            foreach ($value as &$child) {
                self::applyPath($child, $path, $at, $action);
            }
            unset($child);

            return;
        }

        if ($isLast) {
            self::applyToEntries($value, $first, $action);

            return;
        }

        foreach ($value as $name => &$child) {
            if ($first === '*' || self::sameKey((string) $name, $first)) {
                self::applyPath($child, $path, $at + 1, $action);
            }
        }
        unset($child);
    }

    /**
     * A last `*` on an array: its plain values change, its objects and arrays
     * are crossed.
     *
     * @param  array<int, mixed>  $items
     * @param  list<string>  $path
     */
    private static function applyToItems(array &$items, array $path, int $at, string $action): void
    {
        if ($action === 'drop') {
            $items = array_values(array_filter($items, 'is_array'));
        }

        foreach ($items as &$item) {
            if (is_array($item)) {
                self::applyPath($item, $path, $at, $action);
            } else {
                $item = self::change($action, $item);
            }
        }
        unset($item);
    }

    /**
     * Changes (or removes) the entries of `$map` whose key is `$key` (`*`: all
     * of them), keeping the order.
     *
     * @param  array<int|string, mixed>  $map
     */
    private static function applyToEntries(array &$map, string $key, string $action): void
    {
        if ($action === 'drop') {
            foreach (array_keys($map) as $name) {
                if ($key === '*' || self::sameKey((string) $name, $key)) {
                    unset($map[$name]);
                }
            }

            return;
        }

        foreach ($map as $name => &$item) {
            if ($key === '*' || self::sameKey((string) $name, $key)) {
                $item = self::change($action, $item);
            }
        }
        unset($item);
    }

    /** Whether a key of the document is `$key` (already lowercase), without case. */
    private static function sameKey(string $name, string $key): bool
    {
        return strtolower($name) === $key
            || (preg_match('/[\x80-\xFF]/', $name) === 1 && mb_strtolower($name, 'UTF-8') === $key);
    }

    /**
     * For `uri`: whether a query parameter is the one the rule names.
     *
     * @param  list<string>  $path
     */
    private static function namesParameter(array $path, string $name): bool
    {
        return count($path) === 1 && ($path[0] === '*' || self::sameKey($name, $path[0]));
    }

    /**
     * The new value; null to drop it. A value already hidden by another rule is
     * kept as it is, so overlapping rules never hide a hidden value again.
     */
    private static function change(string $action, mixed $value): mixed
    {
        return match ($action) {
            'drop' => null,
            'mask' => self::MASK,
            default => is_string($value) && self::isHidden($value) ? $value : self::partial($value),
        };
    }

    /** Already hashed or masked. */
    private static function isHidden(string $text): bool
    {
        return $text === self::MASK || preg_match('/\Ah:[0-9a-fA-F]{32}\z/', $text) === 1;
    }

    /** `***@example.com` for an email, the network of an IP, the ends of any other text. */
    private static function partial(mixed $value): string
    {
        if (! is_string($value)) {
            return self::MASK;
        }
        if (self::isEmail($value)) {
            return '***@'.substr($value, (int) strrpos($value, '@') + 1);
        }
        if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
            return self::truncateIp($value);
        }

        return self::ends($value);
    }

    /** One `@`, something on each side, a dot in the domain, no space: not a sentence that holds an `@`. */
    private static function isEmail(string $text): bool
    {
        $at = strpos($text, '@');
        if ($at === false || strlen($text) > 254 || $at === 0) {
            return false;
        }

        $domain = substr($text, $at + 1);
        if (str_contains($domain, '@') || self::hasWhitespace($text)) {
            return false;
        }

        $dot = strpos($domain, '.');

        return $dot !== false && $dot > 0 && $dot < strlen($domain) - 1;
    }

    private static function hasWhitespace(string $text): bool
    {
        $found = preg_match('/[\s\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]/u', $text);

        return $found === false ? preg_match('/\s/', $text) === 1 : $found === 1;
    }

    /** The first and last characters of a text (`ad***ce`); a short text is hidden whole. */
    private static function ends(string $text): string
    {
        if (mb_strlen($text, 'UTF-8') <= 6) {
            return self::MASK;
        }

        return mb_substr($text, 0, 2, 'UTF-8').'***'.mb_substr($text, -2, null, 'UTF-8');
    }

    /** IPv4 without its last byte (`203.0.113.0`), IPv6 kept to its /48 (`2001:db8:85a3::`). */
    private static function truncateIp(string $ip): string
    {
        $ip = trim($ip);
        $packed = filter_var($ip, FILTER_VALIDATE_IP) !== false ? inet_pton($ip) : false;
        if ($packed === false) {
            return self::MASK;
        }

        if (strlen($packed) === 4) {
            $bytes = unpack('C3', $packed);

            return sprintf('%d.%d.%d.0', $bytes[1], $bytes[2], $bytes[3]);
        }

        $segments = unpack('n3', $packed);

        return sprintf('%x:%x:%x::', $segments[1], $segments[2], $segments[3]);
    }

    /**
     * Rewrites the parameters of `$uri` (its query, and a fragment written as
     * one, as OAuth does) that `$change` names; null when nothing changed.
     * `$change` gets a decoded name and the raw value, and returns null to keep
     * the parameter, false to drop it, or its new (encoded) value.
     *
     * @param  callable(string, string): (string|false|null)  $change
     */
    private static function rewriteQuery(string $uri, callable $change): ?string
    {
        $hash = strpos($uri, '#');
        $head = $hash === false ? $uri : substr($uri, 0, $hash);
        $fragment = $hash === false ? null : substr($uri, $hash + 1);

        $mark = strpos($head, '?');
        $path = $mark === false ? $head : substr($head, 0, $mark);
        $query = $mark === false ? null : substr($head, $mark + 1);

        $newQuery = $query === null ? null : self::rewritePairs($query, $change);
        $newFragment = $fragment !== null && str_contains($fragment, '=') ? self::rewritePairs($fragment, $change) : null;
        if ($newQuery === null && $newFragment === null) {
            return null;
        }

        $out = $path;
        $query = $newQuery ?? $query;
        if ($query !== null && $query !== '') {
            $out .= '?'.$query;
        }
        $fragment = $newFragment ?? $fragment;
        if ($fragment !== null && $fragment !== '') {
            $out .= '#'.$fragment;
        }

        return $out;
    }

    /**
     * `a=1&b=2` with the parameters `$change` names rewritten; null when none is.
     *
     * @param  callable(string, string): (string|false|null)  $change
     */
    private static function rewritePairs(string $pairs, callable $change): ?string
    {
        $changed = false;
        $kept = [];

        foreach (explode('&', $pairs) as $part) {
            $equals = strpos($part, '=');
            $name = $equals === false ? $part : substr($part, 0, $equals);
            $value = $equals === false ? '' : substr($part, $equals + 1);

            $new = $change(self::decoded($name), $value);
            if ($new === null) {
                $kept[] = $part;
            } elseif ($new !== false) {
                $changed = true;
                $kept[] = $name.'='.$new;
            } else {
                $changed = true;
            }
        }

        return $changed ? implode('&', $kept) : null;
    }

    /** A parameter as the application reads it (`pass%77ord` is `password`, `+` a space). */
    private static function decoded(string $text): string
    {
        if (! str_contains($text, '%') && ! str_contains($text, '+')) {
            return $text;
        }

        $decoded = rawurldecode(str_replace('+', ' ', $text));

        return preg_match('//u', $decoded) === 1 ? $decoded : $text;
    }

    /** A value written back into a query: what is not plain is percent-encoded; `*`, `:` and `@` stay readable. */
    private static function encoded(string $text): string
    {
        return strtr(rawurlencode($text), ['%2A' => '*', '%3A' => ':', '%40' => '@']);
    }
}
