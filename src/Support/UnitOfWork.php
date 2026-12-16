<?php

declare(strict_types=1);

namespace Skeylup\OwlogsAgent\Support;

use Illuminate\Support\Facades\Log;
use Skeylup\OwlogsAgent\Compat\ContextShim;
use Skeylup\OwlogsAgent\Handlers\RemoteHandler;
use Skeylup\OwlogsAgent\Handlers\RemoteHandlerInterface;

/**
 * The units of work running in this process: request, command, scheduled task,
 * job. A unit running inside another one (sync job, Artisan::call) records into
 * it, and only the outermost one amends and flushes. A long command is the
 * exception: its rows do not wait for its end (see nestedBoundary()).
 */
final class UnitOfWork
{
    /** Labels the agent records itself: they never justify a row on their own. */
    private const AUTOMATIC = ['request', 'command', 'scheduled_task', 'job', 'db', 'n+1'];

    /** Age of the oldest buffered row from which a long command flushes. */
    public const NESTED_FLUSH_AFTER_SECONDS = 2.0;

    /** @var array<int, string> the kind of each open unit, outermost first */
    private array $open = [];

    /** @var array<int, int> RemoteHandler::$rowSequence when each unit began */
    private array $marks = [];

    /** The mark of the unit ended last, for record(). */
    private int $since = 0;

    private int $last = 0;

    public function active(): bool
    {
        return $this->open !== [];
    }

    /**
     * @param  string  $kind  request, command, scheduled_task or job
     */
    public function begin(string $kind): int
    {
        $unit = ++$this->last;
        $this->open[$unit] = $kind;
        $this->marks[$unit] = RemoteHandler::$rowSequence;

        return $unit;
    }

    /**
     * Forget the units that never ended (a command that threw): called when a
     * job is popped from a queue, which nothing encloses. Their marks stay, a
     * worker command still ends after its jobs.
     */
    public function reset(): void
    {
        $this->open = [];
    }

    /**
     * Close a unit, and whatever was left open inside it.
     *
     * @return bool true when nothing encloses it
     */
    public function end(int $unit): bool
    {
        // An unknown mark amends nothing.
        $this->since = $this->marks[$unit] ?? PHP_INT_MAX;

        foreach (array_keys($this->marks) as $id) {
            if ($id >= $unit) {
                unset($this->marks[$id]);
            }
        }

        $at = array_search($unit, array_keys($this->open), true);

        if ($at === false) {
            return true;
        }

        $this->open = array_slice($this->open, 0, $at, true);

        return $at === 0;
    }

    /**
     * A unit ended inside another one. A command may run for days and dispatch
     * sync work per message: its rows ship once they are old or many enough.
     * Requests and queued jobs end soon, and flush then.
     */
    public function nestedBoundary(): void
    {
        if (reset($this->open) !== 'command') {
            return;
        }

        $handler = self::handler();

        if ($handler === null) {
            return;
        }

        $oldest = $handler->firstBufferedAt();

        if (($oldest !== null && microtime(true) - $oldest >= self::NESTED_FLUSH_AFTER_SECONDS)
            || $handler->bufferCount() >= (int) config('owlogs.transport.batch_size', 50)) {
            $handler->flush(true);
        }
    }

    /**
     * The unit's own measure. Its duration_ms goes on the rows only for the
     * outermost unit: a nested one has none of its own to give.
     *
     * @param  array<string, mixed>  $meta
     */
    public function measure(string $label, int $startedAt, array $meta, bool $outermost): void
    {
        if (! (config('owlogs.fields.duration_ms') ?? true)) {
            return;
        }

        $durationMs = (hrtime(true) - $startedAt) / 1_000_000;

        if ($outermost) {
            ContextShim::addHidden('duration_ms', (int) round($durationMs));
        }

        ContextShim::pushHidden('measures', [
            'label' => $label,
            'duration_ms' => round($durationMs, 2),
            'meta' => $meta,
        ]);
    }

    /**
     * Ship what was recorded after the last log line: amend the last buffered
     * row of the unit ended last, or, when none is left and the application
     * measured something itself, log one row to carry it.
     */
    public function record(): void
    {
        try {
            $measures = (array) ContextShim::getHidden('measures', []);
            $handler = self::handler();

            if ($measures === [] || $handler === null) {
                return;
            }

            $traceId = ContextShim::getHidden('trace_id');

            // method_exists: a custom handler may only implement the interface.
            if (($traceId === null || is_string($traceId)) && method_exists($handler, 'amendTrace')
                && $handler->amendTrace($traceId, $measures, ContextShim::getHidden('duration_ms'), $this->since)) {
                return;
            }

            if (array_diff(array_column($measures, 'label'), self::AUTOMATIC) !== []) {
                Log::channel('owlogs')->info('owlogs.measures');
            }
        } catch (\Throwable $e) {
            error_log(sprintf('owlogs-agent: recording the measures failed: %s: %s', get_class($e), $e->getMessage()));
        }
    }

    /**
     * The handler of the `owlogs` channel, null when the channel isn't wired
     * to the agent.
     */
    public static function handler(): ?RemoteHandlerInterface
    {
        try {
            foreach (app('log')->channel('owlogs')->getLogger()->getHandlers() as $handler) {
                if ($handler instanceof RemoteHandlerInterface) {
                    return $handler;
                }
            }
        } catch (\Throwable) {
            // Channel may not exist in all configurations.
        }

        return null;
    }
}
