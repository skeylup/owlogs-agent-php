<?php

declare(strict_types=1);

namespace Skeylup\OwlogsAgent\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Skeylup\OwlogsAgent\Jobs\ShipBufferedLogsJob;
use Throwable;

/**
 * The workspace's interception rules (drop / mask / partial an identified
 * value), fetched from the Owlogs server and applied to the rows the ship job
 * is about to send, so the data never leaves the customer's server.
 *
 * Only {@see ShipBufferedLogsJob} calls it, already off the request path:
 * logging itself never fetches anything. Whatever goes wrong (a 500, a
 * timeout, bad JSON, a 404 from a server that has no rules yet) leaves the last
 * good rules in place and the rows are sent: the server applies the same rules
 * to what it receives. `hash` rules stay on the server (the agent has no key).
 *
 * One fetch per `rules.refresh_s` (10 minutes) per application, whatever the
 * number of processes: the state lives in the cache store the agent already
 * uses and a short {@see self::LOCK_KEY} lock lets one worker refetch.
 *
 *   GET <rules url>   X-Api-Key, If-None-Match: "<etag>" when known
 *   200  {"rules": [{"target", "path", "action"}, ...]} + ETag: stored
 *   304  nothing changed
 *   else keep the rules; 401/403/404/410 wait an hour, other failures retry
 *        after a minute, then 2, 4, 8, up to 10 minutes
 */
final class InterceptionRules
{
    /** Cache entry: {etag, rules, next_attempt, fetched_at, failures}. */
    public const STATE_KEY = 'owlogs:rules';

    /** Taken with Cache::add by the worker that refetches, so the others skip the call. */
    public const LOCK_KEY = 'owlogs:rules:lock';

    private const LOCK_TTL_S = 30;

    /** The rules are never dropped for being old while the agent runs. */
    private const STATE_TTL_S = 30 * 86400;

    /** The server has no rules for this key (yet) or refuses it: wait before asking again. */
    private const REFUSED_BACKOFF_S = 3600;

    private const FAILURE_BACKOFF_S = 60;

    private const FAILURE_BACKOFF_MAX_S = 600;

    /** @var array<int|string, mixed>|null the wire rules `$compiled` was built from */
    private ?array $wire = null;

    private ?RuleSet $compiled = null;

    /**
     * The rules to apply to the rows about to be sent, fetched first when they
     * are due. Never throws.
     */
    public function current(): RuleSet
    {
        if (! (bool) config('owlogs.rules.enabled', true)) {
            return RuleSet::none();
        }

        try {
            $state = $this->read();
            if ($this->due($state)) {
                $state = $this->refresh() ?? $state;
            }

            $wire = $state['rules'] ?? null;

            // No state in the cache (flushed, or the store is busy): what this process had stays.
            return is_array($wire) ? $this->compile($wire) : ($this->compiled ?? RuleSet::none());
        } catch (Throwable) {
            return $this->compiled ?? RuleSet::none();
        }
    }

    /**
     * Applies the rules to each row. A row a rule cannot be applied to is sent as
     * it is, and the server applies the rules to it.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public function apply(array $rows): array
    {
        $rules = $this->current();
        if ($rules->isEmpty()) {
            return $rows;
        }

        foreach ($rows as $index => $row) {
            try {
                $rows[$index] = $rules->apply($row);
            } catch (Throwable) {
                // Kept as it is.
            }
        }

        return $rows;
    }

    /**
     * The URL of the rules: `rules.url` (OWLOGS_RULES_URL), else the ingest URL
     * with its trailing `/ingest` replaced by `/rules`. Null when neither is known.
     */
    public static function url(): ?string
    {
        $configured = config('owlogs.rules.url');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $ingest = (string) (config('owlogs.transport.ingest_url') ?: ShipBufferedLogsJob::DEFAULT_INGEST_URL);
        if (preg_match('#/ingest/?$#', $ingest) !== 1) {
            return null;
        }

        return preg_replace('#/ingest/?$#', '/rules', $ingest);
    }

    /**
     * Fetches the rules when no other worker is doing it. The state it leaves in
     * the cache, or null when it did not fetch.
     *
     * @return array<string, mixed>|null
     */
    private function refresh(): ?array
    {
        if (! Cache::add(self::LOCK_KEY, 1, self::LOCK_TTL_S)) {
            return null;
        }

        try {
            // Another worker may have refreshed between the first read and the lock.
            $state = $this->read();
            if (! $this->due($state)) {
                return $state;
            }

            return $this->fetch($state);
        } finally {
            try {
                Cache::forget(self::LOCK_KEY);
            } catch (Throwable) {
                // The lock expires by itself.
            }
        }
    }

    /**
     * @param  array<string, mixed>|null  $state
     * @return array<string, mixed>
     */
    private function fetch(?array $state): array
    {
        $state ??= ['etag' => null, 'rules' => [], 'next_attempt' => 0, 'fetched_at' => 0, 'failures' => 0];
        $url = self::url();
        $apiKey = (string) config('owlogs.api_key');
        $now = time();

        if ($url === null || $apiKey === '') {
            return $this->store($state, ['next_attempt' => $now + self::REFUSED_BACKOFF_S]);
        }

        $timeout = max(1, (int) config('owlogs.rules.timeout_s', 2));
        $headers = ['X-Api-Key' => $apiKey, 'Accept' => 'application/json', 'User-Agent' => 'owlogs-agent/1.0'];
        if (is_string($state['etag'] ?? null) && $state['etag'] !== '') {
            $headers['If-None-Match'] = self::quoted($state['etag']);
        }

        try {
            $response = Http::withHeaders($headers)
                ->timeout($timeout)
                ->withOptions(['connect_timeout' => $timeout, 'allow_redirects' => false])
                ->get($url);
            $status = $response->status();

            if ($status === 304) {
                return $this->store($state, ['failures' => 0, 'fetched_at' => $now, 'next_attempt' => $now + $this->refreshS()]);
            }

            if ($status === 200) {
                $rules = self::wireRules($response->body());
                if ($rules !== null) {
                    $etag = $response->header('ETag');

                    return $this->store($state, [
                        'etag' => $etag !== '' ? $etag : null,
                        'rules' => $rules,
                        'failures' => 0,
                        'fetched_at' => $now,
                        'next_attempt' => $now + $this->refreshS(),
                    ]);
                }
            }

            if (in_array($status, [401, 403, 404, 410], true)) {
                return $this->store($state, ['next_attempt' => $now + self::REFUSED_BACKOFF_S]);
            }
        } catch (Throwable) {
            // A timeout, a refused connection: the last good rules stay.
        }

        return $this->failed($state);
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function failed(array $state): array
    {
        $failures = (int) ($state['failures'] ?? 0) + 1;
        $delay = min(self::FAILURE_BACKOFF_MAX_S, self::FAILURE_BACKOFF_S * 2 ** min($failures - 1, 4));

        return $this->store($state, ['failures' => $failures, 'next_attempt' => time() + $delay]);
    }

    /**
     * The rules of a 200 answer, null when its body is not `{"rules": [...]}`.
     *
     * @return list<array{target: mixed, path: mixed, action: mixed}>|null
     */
    private static function wireRules(string $body): ?array
    {
        $decoded = json_decode($body, true);
        if (! is_array($decoded) || ! isset($decoded['rules']) || ! is_array($decoded['rules']) || ! array_is_list($decoded['rules'])) {
            return null;
        }

        $rules = [];
        foreach ($decoded['rules'] as $rule) {
            if (is_array($rule)) {
                $rules[] = ['target' => $rule['target'] ?? null, 'path' => $rule['path'] ?? null, 'action' => $rule['action'] ?? null];
            }
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function store(array $state, array $changes): array
    {
        $state = array_merge($state, $changes);
        Cache::put(self::STATE_KEY, $state, self::STATE_TTL_S);

        return $state;
    }

    /** @return array<string, mixed>|null */
    private function read(): ?array
    {
        $state = Cache::get(self::STATE_KEY);

        return is_array($state) ? $state : null;
    }

    /** @param  array<string, mixed>|null  $state */
    private function due(?array $state): bool
    {
        return $state === null || (int) ($state['next_attempt'] ?? 0) <= time();
    }

    /**
     * The rules compiled once, again only when the cached ones changed.
     *
     * @param  array<int|string, mixed>  $wire
     */
    private function compile(array $wire): RuleSet
    {
        if ($this->compiled === null || $this->wire !== $wire) {
            $this->compiled = RuleSet::fromWire($wire);
            $this->wire = $wire;
        }

        return $this->compiled;
    }

    private function refreshS(): int
    {
        return max(60, (int) config('owlogs.rules.refresh_s', 600));
    }

    /** An ETag is sent back as the server wrote it, quoted when it came bare. */
    private static function quoted(string $etag): string
    {
        return str_starts_with($etag, '"') || str_starts_with($etag, 'W/') ? $etag : '"'.$etag.'"';
    }
}
