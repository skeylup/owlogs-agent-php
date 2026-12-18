<?php

declare(strict_types=1);

namespace Skeylup\OwlogsAgent\Listeners;

use Illuminate\Support\Facades\Log;
use Skeylup\OwlogsAgent\Support\Redactor;
use Throwable;

/**
 * Under Octane, logs `[octane.req.leak_signal]` when a worker RETAINS more
 * than `octane.leak_signal_threshold_mb` between the start and the end of a
 * request. The per-request delta, not the peak: on a long-lived worker
 * `memory_get_peak_usage()` adds up every request it ever served, so it
 * cannot say which one leaks. Owlogs' memory tool (`kind=leaks`) ranks
 * routes by these lines.
 *
 * The snapshot is a static: Octane reuses the container across requests and
 * resets parts of it, a static survives both.
 */
final class TrackOctaneMemoryDelta
{
    private const BYTES_PER_MB = 1024 * 1024;

    private static ?int $startBytes = null;

    /** Octane's RequestReceived. */
    public function whenReceived(object $event): void
    {
        self::$startBytes = memory_get_usage(true);
    }

    /** Octane's RequestTerminated. */
    public function whenTerminated(object $event): void
    {
        $startBytes = self::$startBytes;
        self::$startBytes = null;

        if ($startBytes === null) {
            return;
        }

        $endBytes = memory_get_usage(true);
        $deltaMb = intdiv($endBytes - $startBytes, self::BYTES_PER_MB);
        $startMb = intdiv($startBytes, self::BYTES_PER_MB);

        if ($deltaMb < (int) config('owlogs.octane.leak_signal_threshold_mb', 5)) {
            return;
        }

        // A freshly booted worker warms its lazy services (autoloader, route
        // cache, container) on its first requests: that is its baseline, not
        // a leak. A worker that started the request this small has not
        // warmed up yet.
        if ($startMb < (int) config('owlogs.octane.boot_skip_threshold_mb', 50)) {
            return;
        }

        try {
            $this->log($event, $deltaMb, $startMb, $endBytes);
        } catch (Throwable) {
            // Never break the worker over a diagnostic line.
        }
    }

    private function log(object $event, int $deltaMb, int $startMb, int $endBytes): void
    {
        $request = $event->request ?? null;
        $route = is_object($request) && method_exists($request, 'route') ? $request->route() : null;

        Log::channel('owlogs')?->warning('[octane.req.leak_signal] worker retained '.$deltaMb.'MB after request', [
            'delta_mb' => $deltaMb,
            'start_mb' => $startMb,
            'end_mb' => intdiv($endBytes, self::BYTES_PER_MB),
            'peak_mb' => intdiv(memory_get_peak_usage(true), self::BYTES_PER_MB),
            'uri' => is_object($request) && method_exists($request, 'fullUrl') ? app(Redactor::class)->redactUri((string) $request->fullUrl()) : null,
            'method' => is_object($request) && method_exists($request, 'method') ? $request->method() : null,
            'route_name' => is_object($route) && method_exists($route, 'getName') ? $route->getName() : null,
            'route_action' => is_object($route) && method_exists($route, 'getActionName') ? $route->getActionName() : null,
            'worker_pid' => getmypid(),
        ]);
    }

    /** Test seam: forget the start snapshot. */
    public static function resetForTesting(): void
    {
        self::$startBytes = null;
    }
}
