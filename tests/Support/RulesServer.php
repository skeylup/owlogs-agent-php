<?php

declare(strict_types=1);

namespace Skeylup\OwlogsAgent\Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Skeylup\OwlogsAgent\Support\InterceptionRules;
use Throwable;

/** A fake Owlogs server for the interception rules: `GET /rules` answers what a test queued, `/ingest` accepts. */
final class RulesServer
{
    public const RULES_URL = 'https://owlogs.test/api/owlogs/rules';

    public const INGEST_URL = 'https://owlogs.test/api/owlogs/ingest';

    /** @var array<string, mixed> the Guzzle options of the last rules request */
    public static array $rulesOptions = [];

    /** Rules requests served, the ones that threw (a timeout) included: Laravel does not record those. */
    public static int $attempts = 0;

    /**
     * Each rules request gets the next reply (a response, or an exception to throw).
     *
     * @param  list<PromiseInterface|Throwable>  $replies
     * @param  (callable(): void)|null  $whileFetching  runs when a rules request is served
     */
    public static function fake(array $replies, ?callable $whileFetching = null): void
    {
        self::$rulesOptions = [];
        self::$attempts = 0;

        Http::fake(function (Request $request, array $options = []) use (&$replies, $whileFetching) {
            if (! str_ends_with($request->url(), '/rules')) {
                return Http::response('', 202);
            }

            self::$rulesOptions = $options;
            self::$attempts++;
            if ($whileFetching !== null) {
                $whileFetching();
            }

            $reply = array_shift($replies);
            if ($reply instanceof Throwable) {
                throw $reply;
            }

            return $reply ?? Http::response('', 500);
        });
    }

    /** @param  list<array<string, mixed>>  $rules */
    public static function rules(array $rules, string $etag = '"v1"'): PromiseInterface
    {
        return Http::response(['rules' => $rules], 200, ['ETag' => $etag]);
    }

    /** What a rules fetch gets when it fails, by the kind of failure. */
    public static function failure(string $kind): PromiseInterface|Throwable
    {
        return match ($kind) {
            'a 500' => Http::response('boom', 500),
            'a timeout' => new ConnectionException('cURL error 28: Operation timed out'),
            'invalid JSON' => Http::response('{nope', 200),
            'an unexpected body' => Http::response(['unexpected' => true], 200),
            'rules that are not a list' => Http::response(['rules' => ['a' => 1]], 200),
            'a redirect' => Http::response('', 302, ['Location' => 'https://elsewhere.test/rules']),
        };
    }

    /** The rules requests, with their responses. */
    public static function rulesCalls(): Collection
    {
        return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/rules'))->values();
    }

    /** The batches the ingest endpoint received, decoded. */
    public static function ingested(): array
    {
        return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/ingest'))
            ->map(fn (array $call): array => json_decode((string) gzdecode($call[0]->body()), true, flags: JSON_THROW_ON_ERROR))
            ->values()
            ->all();
    }

    /** Makes the cached rules due for a new fetch, as if the refresh delay had passed. */
    public static function makeDue(): void
    {
        $state = Cache::get(InterceptionRules::STATE_KEY);
        $state['next_attempt'] = time() - 1;
        Cache::put(InterceptionRules::STATE_KEY, $state, 3600);
    }
}
