<?php

declare(strict_types=1);

namespace Skeylup\OwlogsAgent;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Octane\Events\TaskTerminated;
use Laravel\Octane\Events\WorkerStarting;
use Laravel\Octane\Events\WorkerStopping;
use Livewire\ComponentHookRegistry;
use Nuwave\Lighthouse\Events\StartExecution;
use Skeylup\OwlogsAgent\Compat\ContextShim;
use Skeylup\OwlogsAgent\Compat\IdShim;
use Skeylup\OwlogsAgent\Console\DoctorCommand;
use Skeylup\OwlogsAgent\Console\EmitTestLogsCommand;
use Skeylup\OwlogsAgent\Console\InstallCommand;
use Skeylup\OwlogsAgent\Flushing\EndOfRequestPolicy;
use Skeylup\OwlogsAgent\Flushing\FlushPolicy;
use Skeylup\OwlogsAgent\Flushing\OctaneWindowPolicy;
use Skeylup\OwlogsAgent\Flushing\RuntimeDetector;
use Skeylup\OwlogsAgent\GraphQL\OwlogsLighthouseListener;
use Skeylup\OwlogsAgent\Handlers\RemoteHandlerInterface;
use Skeylup\OwlogsAgent\Handlers\RemoteLogChannel;
use Skeylup\OwlogsAgent\Listeners\TrackOctaneMemoryDelta;
use Skeylup\OwlogsAgent\Livewire\OwlogsLivewireHook;
use Skeylup\OwlogsAgent\Middleware\AddLogContext;
use Skeylup\OwlogsAgent\Support\InterceptionRules;
use Skeylup\OwlogsAgent\Support\Redactor;
use Skeylup\OwlogsAgent\Support\Sampler;
use Skeylup\OwlogsAgent\Support\UnitOfWork;
use Skeylup\OwlogsAgent\Transport\FileLogBufferStore;
use Skeylup\OwlogsAgent\Transport\InMemoryLogBufferStore;
use Skeylup\OwlogsAgent\Transport\LogBufferStore;
use Skeylup\OwlogsAgent\Transport\RedisLogBufferStore;

class OwlogsAgentServiceProvider extends ServiceProvider
{
    /** @var array<int, array{int, int, bool}> running jobs: unit, start, nested */
    private array $jobUnits = [];

    /** @var array<string, array<string, mixed>> caller context of a sync job, by job uuid */
    private array $syncCallers = [];

    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__.'/../config/owlogs.php',
            'owlogs'
        );

        // Registered in register() — not boot() — because Livewire's own
        // service provider calls ComponentHookRegistry::boot() during its
        // boot(), which snapshots the registered hooks at that moment and
        // wires mount/hydrate listeners only for those known then. A hook
        // added later silently never fires.
        $this->registerLivewireHook();

        $this->app->singleton(FlushPolicy::class, function (): FlushPolicy {
            $override = config('owlogs.transport.flush_strategy');

            if ($override === 'octane') {
                return new OctaneWindowPolicy;
            }

            if ($override === 'end_of_request') {
                return new EndOfRequestPolicy;
            }

            return RuntimeDetector::isOctane()
                ? new OctaneWindowPolicy
                : new EndOfRequestPolicy;
        });

        $this->app->singleton(LogBufferStore::class, function (): LogBufferStore {
            $driver = (string) config('owlogs.transport.buffer_store', 'redis');

            if ($driver === 'file') {
                $path = (string) (config('owlogs.transport.file_path')
                    ?: storage_path('app/owlogs/buffer.jsonl'));

                return new FileLogBufferStore($path);
            }

            if ($driver === 'memory') {
                return new InMemoryLogBufferStore;
            }

            return new RedisLogBufferStore(
                (string) config('owlogs.transport.redis_connection', 'default'),
                (string) config('owlogs.transport.redis_key', 'owlogs:buffer'),
            );
        });

        // Octane-safe: both take no request/config state in their
        // constructors and read config('owlogs.redaction') /
        // config('owlogs.sampling') lazily per call.
        $this->app->singleton(Redactor::class, static fn (): Redactor => new Redactor);
        $this->app->singleton(Sampler::class, static fn (): Sampler => new Sampler);

        // Holds the compiled interception rules between two ship jobs of a long-lived worker.
        $this->app->singleton(InterceptionRules::class, static fn (): InterceptionRules => new InterceptionRules);

        // An instance, so that an Octane sandbox shares it with the listeners.
        $this->app->instance(UnitOfWork::class, new UnitOfWork);
    }

    public function boot(): void
    {
        if (! config('owlogs.enabled', true)) {
            return;
        }

        $this->registerLogChannel();

        /** @var Kernel $kernel */
        $kernel = $this->app->make(Kernel::class);
        $kernel->prependMiddleware(AddLogContext::class);

        $this->registerQueueContext();
        $this->registerCommandContext();
        $this->registerAutoInstrumentation();
        $this->registerAutoLogger();
        // After the auto logger: its job.completed / job.failed /
        // schedule.failed rows belong to the unit, and are written before it
        // is amended, flushed and the caller's context comes back.
        $this->registerScheduleContext();
        $this->registerJobBoundary();
        $this->registerSyncJobRestore();
        $this->registerGraphqlHook();
        $this->registerFlushHooks();

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/owlogs.php' => config_path('owlogs.php'),
            ], 'owlogs-agent-config');

            $this->commands([
                DoctorCommand::class,
                EmitTestLogsCommand::class,
                InstallCommand::class,
            ]);
        }
    }

    /**
     * Auto-define the `owlogs` log channel and (optionally) append it to the
     * `stack` channel so consumers don't have to edit config/logging.php or
     * LOG_STACK for logs to flow.
     *
     * A pre-existing `owlogs` channel definition is never overwritten, and
     * the stack injection preserves any custom channel list the user had
     * already built (e.g. array_filter([...slack_dedup...])).
     */
    private function registerLogChannel(): void
    {
        if (! config()->has('logging.channels.owlogs')) {
            config(['logging.channels.owlogs' => [
                'driver' => 'custom',
                'via' => RemoteLogChannel::class,
                'level' => env('LOG_LEVEL', 'debug'),
                'tap' => [LogContextTap::class],
            ]]);
        }

        if (! config('owlogs.auto_register_stack', true)) {
            return;
        }

        // Only inject into `stack` if the user actually has one; avoid
        // materialising a half-baked stack definition otherwise.
        if (! config()->has('logging.channels.stack.channels')) {
            return;
        }

        $stack = (array) config('logging.channels.stack.channels', []);

        if (! in_array('owlogs', $stack, true)) {
            config(['logging.channels.stack.channels' => [...$stack, 'owlogs']]);
        }
    }

    /**
     * Carry the agent's context with queued jobs where Laravel has no Context
     * (before 11). Registered before the other job listeners, so that they all
     * see the job's context.
     */
    private function registerPolyfillPropagation(): void
    {
        if (ContextShim::available()) {
            return;
        }

        Queue::createPayloadUsing(static fn (): array => [ContextShim::PAYLOAD_KEY => ContextShim::dehydrate()]);

        Event::listen(JobProcessing::class, static function (JobProcessing $event): void {
            ContextShim::hydrate((array) ($event->job->payload()[ContextShim::PAYLOAD_KEY] ?? []));
        });
    }

    /**
     * A job that runs inside its caller's process (sync, deferred) takes over
     * the context, and Laravel does not give it back: without this, the rest of
     * the request would be logged as that job.
     */
    private function registerSyncJobRestore(): void
    {
        if (! config('owlogs.queue.enabled', true)) {
            return;
        }

        // Runs when the payload is built, right before the job starts.
        Queue::createPayloadUsing(function ($connection, $queue, array $payload): array {
            if (isset($payload['uuid']) && $this->runsInCaller((string) $connection)) {
                $this->syncCallers[$payload['uuid']] = ContextShim::snapshot();
            }

            return [];
        });

        $restore = function (object $event): void {
            $uuid = $event->job->payload()['uuid'] ?? null;

            if ($uuid === null || ! isset($this->syncCallers[$uuid])) {
                return;
            }

            // Inside another unit, what the job measured stays in it.
            $measures = $this->app->make(UnitOfWork::class)->active()
                ? ContextShim::getHidden('measures')
                : null;

            ContextShim::restore($this->syncCallers[$uuid]);
            unset($this->syncCallers[$uuid]);

            if ($measures !== null) {
                ContextShim::addHidden('measures', $measures);
            }
        };

        Event::listen(JobProcessed::class, $restore);

        // A thrown failure skips JobProcessed. JobFailed alone is not the end
        // of the job: $this->fail() fires it while handle() still runs.
        $thrown = [];
        Event::listen(JobExceptionOccurred::class, static function (JobExceptionOccurred $event) use (&$thrown): void {
            $uuid = $event->job->payload()['uuid'] ?? null;

            if ($uuid !== null) {
                $thrown[$uuid] = true;
            }
        });
        Event::listen(JobFailed::class, static function (JobFailed $event) use (&$thrown, $restore): void {
            $uuid = $event->job->payload()['uuid'] ?? null;

            if ($uuid !== null && isset($thrown[$uuid])) {
                unset($thrown[$uuid]);
                $restore($event);
            }
        });

        // Fires once the job is over, however it ended (recent Laravel only).
        $attempted = 'Illuminate\Queue\Events\JobAttempted';
        if (class_exists($attempted)) {
            Event::listen($attempted, $restore);
        }
    }

    /**
     * Register context enrichment for queue jobs.
     */
    private function registerQueueContext(): void
    {
        if (! config('owlogs.queue.enabled', true)) {
            return;
        }

        $this->registerPolyfillPropagation();

        // $context is Illuminate\Log\Context\Repository on Laravel 11+ and the
        // ContextShim before that. Untyped so the class doesn't have to resolve
        // at parse time where Repository does not exist.
        ContextShim::hydrated(function ($context): void {
            $fields = config('owlogs.fields', []);

            // Capture the dispatcher's span_id as our parent BEFORE the new
            // job-run span_id overwrites it. Laravel auto-propagates hidden
            // Context keys into job payloads, so at this point `span_id`
            // holds the value that was current when the job was dispatched
            // (HTTP request, scheduled task, or another job).
            if (($fields['parent_span_id'] ?? true) && $context->hasHidden('span_id')) {
                $context->addHidden('parent_span_id', (string) $context->getHidden('span_id'));
            }

            if ($fields['span_id'] ?? true) {
                $context->addHidden('span_id', IdShim::ulid());
            }

            // Dispatched from outside any trace: the job starts one.
            if (($fields['trace_id'] ?? true) && ! $context->hasHidden('trace_id')) {
                $context->addHidden('trace_id', IdShim::ulid());
            }

            if ($fields['origin'] ?? true) {
                $context->addHidden('origin', 'queue');
            }

            // Defensive fill: if the dispatcher didn't set these (e.g. job
            // dispatched from a bare CLI, tinker, or an external process),
            // populate them from config so log rows are never missing the
            // app identity. addHiddenIf() never overwrites an existing value.
            if (($fields['app_name'] ?? true) && ! $context->hasHidden('app_name')) {
                $context->addHidden('app_name', (string) config('app.name'));
            }
            if (($fields['app_env'] ?? true) && ! $context->hasHidden('app_env')) {
                $context->addHidden('app_env', (string) config('app.env'));
            }
            if (($fields['app_url'] ?? true) && ! $context->hasHidden('app_url')) {
                $context->addHidden('app_url', (string) config('app.url'));
            }
            if (($fields['git_sha'] ?? true) && ! $context->hasHidden('git_sha')) {
                $sha = AddLogContext::resolveGitSha();
                if ($sha !== null) {
                    $context->addHidden('git_sha', $sha);
                }
            }
        });

        Queue::before(function (JobProcessing $event): void {
            $units = $this->app->make(UnitOfWork::class);
            $nested = $units->active() && $this->runsInCaller($event->connectionName);

            if (! $nested) {
                $units->reset();
                // Defensive clear: Laravel hydrates Context from the job payload,
                // but measures/breadcrumbs pushed during a previous job on the
                // same worker can survive if the payload omits those keys.
                ContextShim::forgetHidden('measures');
                ContextShim::forgetHidden('breadcrumbs');
            } else {
                // The job's context replaced the caller's: take its measures
                // back, the job records into them.
                $uuid = $event->job->payload()['uuid'] ?? null;

                if ($uuid !== null && isset($this->syncCallers[$uuid]['measures'])) {
                    ContextShim::addHidden('measures', $this->syncCallers[$uuid]['measures']);
                }
            }

            $this->jobUnits[spl_object_id($event->job)] = [$units->begin('job'), hrtime(true), $nested];
            // The dispatcher's duration is not the job's.
            ContextShim::forgetHidden('duration_ms');
            // Only set below when the job has public properties: without this
            // a job without any would carry its dispatcher's or predecessor's.
            ContextShim::forgetHidden('job_props');

            $queueFields = config('owlogs.queue.fields', []);

            if ($queueFields['job_class'] ?? true) {
                ContextShim::addHidden('job_class', $event->job->resolveName());
            }

            if ($queueFields['job_attempt'] ?? true) {
                ContextShim::addHidden('job_attempt', $event->job->attempts());
            }

            if ($queueFields['queue_name'] ?? true) {
                ContextShim::addHidden('queue_name', $event->job->getQueue());
            }

            if ($queueFields['connection_name'] ?? true) {
                ContextShim::addHidden('connection_name', $event->connectionName);
            }

            $this->addJobProperties($event);
        });
    }

    /** A sync or deferred job runs inside the process of what dispatched it. */
    private function runsInCaller(string $connection): bool
    {
        return in_array(config('queue.connections.'.$connection.'.driver'), ['sync', 'deferred'], true);
    }

    /**
     * End the job's unit once every row about it is written, however it ended.
     * The outermost unit is amended, then flushed (FlushPolicy: the Octane
     * batch window is respected, classic workers force-flush).
     */
    private function registerJobBoundary(): void
    {
        if (! config('owlogs.queue.enabled', true)) {
            return;
        }

        Event::listen(JobProcessed::class, function (JobProcessed $event): void {
            $this->endJob($event->job, true);
        });

        // A thrown failure skips JobProcessed. A worker ends with JobAttempted
        // (missing on old Laravel); a sync job with the JobFailed that follows
        // the exception.
        $attempted = 'Illuminate\Queue\Events\JobAttempted';
        $hasAttempted = class_exists($attempted);
        $thrown = [];

        Event::listen(JobExceptionOccurred::class, function (JobExceptionOccurred $event) use (&$thrown, $hasAttempted): void {
            if (! $this->runsInCaller($event->connectionName)) {
                if (! $hasAttempted) {
                    $this->endJob($event->job, false);
                }
            } elseif ($event->job->hasFailed()) {
                // It called fail() before throwing: no JobFailed will follow.
                $this->endJob($event->job, false);
            } else {
                $thrown[spl_object_id($event->job)] = true;
            }
        });

        Event::listen(JobFailed::class, function (JobFailed $event) use (&$thrown): void {
            if (isset($thrown[spl_object_id($event->job)])) {
                unset($thrown[spl_object_id($event->job)]);
                $this->endJob($event->job, false);
            }
        });

        if ($hasAttempted) {
            Event::listen($attempted, function (object $event): void {
                $this->endJob($event->job, false);
            });
        }
    }

    private function endJob(object $job, bool $succeeded): void
    {
        $id = spl_object_id($job);

        if (! isset($this->jobUnits[$id])) {
            return;
        }

        [$unit, $startedAt, $nested] = $this->jobUnits[$id];
        unset($this->jobUnits[$id]);

        $units = $this->app->make(UnitOfWork::class);
        // A queued job is its own unit, whatever the worker command around it.
        $outermost = $units->end($unit) || ! $nested;

        // The agent's own jobs and plumbing are not units worth measuring.
        $name = $job->resolveName();
        $internal = $this->app->make(AutoLogger::class)->isInternalJob($name);

        if (! $internal) {
            $units->measure('job', $startedAt, ['job' => $name], $outermost);
        }

        if (! $outermost) {
            $units->nestedBoundary();

            return;
        }

        if (! $internal) {
            $units->record();
        }

        $this->onRequestBoundary();

        // After a failure they stay, for the report() the worker writes next;
        // the next job clears them.
        if ($succeeded) {
            ContextShim::forgetHidden('measures');
            ContextShim::forgetHidden('duration_ms');
        }
    }

    /**
     * Wire runtime-appropriate flush triggers.
     *
     * - Non-Octane (PHP-FPM / classic CLI / queue:work) → Laravel's
     *   terminating() hook + the shutdown function already registered in
     *   RemoteHandler::write() cover end-of-request.
     * - Octane (all servers) → RequestTerminated, TaskTerminated,
     *   WorkerStopping delegate to the policy (check the 2s / 20-log
     *   window, not a force flush).
     * - Octane on Swoole → Octane::tick fires every second so records
     *   emitted during an idle period still ship within the window.
     */
    private function registerFlushHooks(): void
    {
        if (RuntimeDetector::isOctane()) {
            // Before the flush hooks: the leak line ships at the same boundary.
            $this->registerOctaneMemoryTracking();
            $this->registerOctaneFlushHooks();

            return;
        }

        $this->app->terminating(function (): void {
            $this->onRequestBoundary();
        });
    }

    private function registerOctaneMemoryTracking(): void
    {
        if (! config('owlogs.octane.memory_tracking', true)
            || ! class_exists(RequestReceived::class)
            || ! class_exists(RequestTerminated::class)) {
            return;
        }

        $tracker = new TrackOctaneMemoryDelta;
        Event::listen(RequestReceived::class, fn (object $event) => $tracker->whenReceived($event));
        Event::listen(RequestTerminated::class, fn (object $event) => $tracker->whenTerminated($event));
    }

    private function registerOctaneFlushHooks(): void
    {
        if (class_exists(RequestTerminated::class)) {
            Event::listen(RequestTerminated::class, fn () => $this->onRequestBoundary());
        }

        if (class_exists(TaskTerminated::class)) {
            Event::listen(TaskTerminated::class, fn () => $this->onRequestBoundary());
        }

        if (class_exists(WorkerStopping::class)) {
            Event::listen(WorkerStopping::class, fn () => $this->onWorkerStopping());
        }

        if (class_exists(WorkerStarting::class) && RuntimeDetector::octaneServer() === 'swoole') {
            Event::listen(WorkerStarting::class, function (): void {
                $facade = 'Laravel\\Octane\\Facades\\Octane';
                if (! class_exists($facade)) {
                    return;
                }

                try {
                    $facade::tick('owlogs-flush', function (): void {
                        $this->onTick();
                    })->seconds(1)->immediate();
                } catch (\Throwable) {
                    // Tick registration is best-effort; failures must not
                    // block worker startup.
                }
            });
        }
    }

    private function onRequestBoundary(): void
    {
        $handler = $this->resolveRemoteHandler();
        if ($handler === null) {
            return;
        }

        app(FlushPolicy::class)->onRequestBoundary($handler);
    }

    private function onWorkerStopping(): void
    {
        $handler = $this->resolveRemoteHandler();
        if ($handler === null) {
            return;
        }

        app(FlushPolicy::class)->onWorkerStopping($handler);
    }

    private function onTick(): void
    {
        $handler = $this->resolveRemoteHandler();
        if ($handler === null) {
            return;
        }

        app(FlushPolicy::class)->onTick($handler);
    }

    /**
     * Resolve the RemoteHandler attached to the `owlogs` channel.
     * Returns null when the channel isn't wired up (e.g. non-http/queue
     * contexts, or the user has replaced the channel definition).
     *
     * Uses the marker interface so both the Monolog 2 and Monolog 3 handler
     * variants (RemoteHandlerV2 / RemoteHandlerV3) are matched.
     */
    private function resolveRemoteHandler(): ?RemoteHandlerInterface
    {
        return UnitOfWork::handler();
    }

    /**
     * Register context enrichment for artisan commands.
     */
    private function registerCommandContext(): void
    {
        if (! config('owlogs.commands.enabled', true)) {
            return;
        }

        $ignore = ['schedule:run', 'schedule:finish', 'package:discover', 'queue:work', 'queue:listen', 'pail'];
        // One entry per running command: what it was called from, and when.
        $running = [];
        // The trace of the last command that nothing had called.
        $finishedTrace = null;

        Event::listen(CommandStarting::class, function (CommandStarting $event) use ($ignore, &$running, &$finishedTrace): void {
            if (in_array($event->command, $ignore, true)) {
                return;
            }

            $fields = config('owlogs.fields', []);

            // A process running several commands: each starts its own trace.
            if ($running === [] && $finishedTrace !== null && ContextShim::getHidden('trace_id') === $finishedTrace) {
                foreach (['trace_id', 'span_id', 'user_id', 'command_args'] as $key) {
                    ContextShim::forgetHidden($key);
                }
            }

            $unit = $this->app->make(UnitOfWork::class)->begin('command');
            $running[] = [$event->command, ContextShim::snapshot(), hrtime(true), $unit];

            if ($fields['trace_id'] ?? true) {
                ContextShim::addHiddenIf('trace_id', IdShim::ulid());
            }

            if ($fields['span_id'] ?? true) {
                ContextShim::addHiddenIf('span_id', IdShim::ulid());
            }

            if ($fields['origin'] ?? true) {
                ContextShim::addHidden('origin', 'cli');
            }

            // App identity — mirrors AddLogContext for CLI so log rows
            // dispatched from artisan (and any queue jobs chained from them)
            // carry app_name / app_env / app_url just like HTTP requests.
            if ($fields['app_name'] ?? true) {
                ContextShim::addHiddenIf('app_name', (string) config('app.name'));
            }
            if ($fields['app_env'] ?? true) {
                ContextShim::addHiddenIf('app_env', (string) config('app.env'));
            }
            if ($fields['app_url'] ?? true) {
                ContextShim::addHiddenIf('app_url', (string) config('app.url'));
            }

            if ($fields['git_sha'] ?? true) {
                $sha = AddLogContext::resolveGitSha();
                if ($sha !== null) {
                    ContextShim::addHiddenIf('git_sha', $sha);
                }
            }

            // Authenticated CLI user (rare but possible — e.g. a command that
            // impersonates a user before dispatching domain logic).
            if ($fields['user_id'] ?? true) {
                try {
                    if (Auth::hasUser()) {
                        ContextShim::addHiddenIf('user_id', Auth::id());
                    }
                } catch (\Throwable) {
                    // Auth may not be bootable in every CLI context.
                }
            }

            ContextShim::addHidden('command_name', $event->command ?? 'unknown');

            if ($event->input) {
                $args = (string) $event->input;
                if ($args !== '') {
                    ContextShim::addHidden('command_args', Str::limit($args, 500));
                }
            }
        });

        Event::listen(CommandFinished::class, function (CommandFinished $event) use ($ignore, &$running, &$finishedTrace): void {
            if (in_array($event->command, $ignore, true)) {
                return;
            }

            // A command that threw never finishes: drop what it left above the
            // one that does.
            $names = array_column($running, 0);
            $at = array_search($event->command, array_reverse($names, true), true);

            if ($at === false) {
                return;
            }

            [, $caller, $startTime, $unit] = array_splice($running, $at)[0];

            $units = $this->app->make(UnitOfWork::class);
            $outermost = $units->end($unit);
            $units->measure('command', $startTime, ['command' => $event->command], $outermost);

            if ($outermost) {
                $units->record();
                $this->onRequestBoundary();
            } else {
                $units->nestedBoundary();
            }

            // Called from a request, a job or another command: that execution
            // goes on. Otherwise the context stays for what the process still
            // logs while ending.
            if (! $outermost || $running !== [] || in_array($caller['origin'] ?? null, ['http', 'queue', 'schedule'], true)) {
                // Nested: what the command measured stays in the caller's.
                $measures = $outermost ? null : ContextShim::getHidden('measures');
                ContextShim::restore($caller);

                if ($measures !== null) {
                    ContextShim::addHidden('measures', $measures);
                }

                return;
            }

            $finishedTrace = ContextShim::getHidden('trace_id');

            foreach (['measures', 'breadcrumbs'] as $key) {
                ContextShim::forgetHidden($key);
            }
        });
    }

    /**
     * Register context enrichment for scheduled tasks (Schedule::job/call/command).
     *
     * Without this, jobs dispatched via Schedule::job() inherit an empty Context
     * because schedule:run is excluded from CommandStarting handling — the job is
     * dispatched inside the schedule:run process before any trace_id is set.
     */
    private function registerScheduleContext(): void
    {
        if (! config('owlogs.commands.enabled', true)) {
            return;
        }

        // The running task: its start, its unit and the context it was run from.
        $running = null;

        Event::listen(ScheduledTaskStarting::class, function (ScheduledTaskStarting $event) use (&$running): void {
            $fields = config('owlogs.fields', []);
            $units = $this->app->make(UnitOfWork::class);
            $nested = $units->active();
            $running = [hrtime(true), $units->begin('scheduled_task'), ContextShim::snapshot()];

            // Run from a request or a command: stays in its trace.
            if (($fields['trace_id'] ?? true) && ! ($nested && ContextShim::hasHidden('trace_id'))) {
                ContextShim::addHidden('trace_id', IdShim::ulid());
            }

            if ($fields['span_id'] ?? true) {
                ContextShim::addHidden('span_id', IdShim::ulid());
            }

            if ($fields['origin'] ?? true) {
                ContextShim::addHidden('origin', 'schedule');
            }

            if ($fields['app_name'] ?? true) {
                ContextShim::addHiddenIf('app_name', (string) config('app.name'));
            }
            if ($fields['app_env'] ?? true) {
                ContextShim::addHiddenIf('app_env', (string) config('app.env'));
            }
            if ($fields['app_url'] ?? true) {
                ContextShim::addHiddenIf('app_url', (string) config('app.url'));
            }

            if ($fields['git_sha'] ?? true) {
                $sha = AddLogContext::resolveGitSha();
                if ($sha !== null) {
                    ContextShim::addHiddenIf('git_sha', $sha);
                }
            }

            ContextShim::addHidden('scheduled_task', $event->task->getSummaryForDisplay());
        });

        $cleanup = function ($event) use (&$running): void {
            // A skipped task never started, and a failed exit code is reported
            // after the task finished.
            if ($running === null) {
                return;
            }

            [$startTime, $unit, $caller] = $running;
            $running = null;

            $units = $this->app->make(UnitOfWork::class);
            $outermost = $units->end($unit);
            $units->measure('scheduled_task', $startTime, ['task' => $event->task->getSummaryForDisplay()], $outermost);

            if (! $outermost) {
                $units->nestedBoundary();
                $measures = ContextShim::getHidden('measures');
                ContextShim::restore($caller);

                if ($measures !== null) {
                    ContextShim::addHidden('measures', $measures);
                }

                return;
            }

            $units->record();
            $this->onRequestBoundary();

            foreach (['trace_id', 'span_id', 'origin', 'scheduled_task', 'duration_ms', 'measures', 'breadcrumbs'] as $key) {
                ContextShim::forgetHidden($key);
            }
        };

        Event::listen(ScheduledTaskFinished::class, $cleanup);
        Event::listen(ScheduledTaskFailed::class, $cleanup);
        Event::listen(ScheduledTaskSkipped::class, $cleanup);
    }

    /**
     * Auto-instrument DB queries via QueryTracker.
     */
    private function registerAutoInstrumentation(): void
    {
        $measureConfig = config('owlogs.measure', []);

        if ($measureConfig['db_queries'] ?? false) {
            $tracker = new QueryTracker;
            $this->app->instance(QueryTracker::class, $tracker);

            DB::listen(fn ($query) => $tracker->track($query));

            // Reset between requests (Octane-safe)
            $this->app->terminating(fn () => $tracker->reset());
        }
    }

    /**
     * Register automatic lifecycle event logging.
     */
    private function registerAutoLogger(): void
    {
        $autoLogger = new AutoLogger;
        $autoLogger->register();
        $this->app->instance(AutoLogger::class, $autoLogger);

        // Reset per-request state (e.g. the first-query-per-connection set
        // used to flag `includes_connect`). Octane-safe: terminating fires
        // on RequestTerminated and after each queue job.
        $this->app->terminating(static fn () => $autoLogger->resetRequestState());
    }

    /**
     * Wire a Livewire ComponentHook so update endpoints get logged as
     * `POST /livewire — Component::method` instead of the opaque hashed URL.
     *
     * No-op when Livewire isn't installed — keeps the agent compatible with
     * classic Laravel / Inertia / API-only projects. Calls ComponentHookRegistry
     * directly (not the facade) so we don't depend on LivewireServiceProvider's
     * `register()` having already run.
     */
    private function registerLivewireHook(): void
    {
        if (! config('owlogs.enabled', true)) {
            return;
        }

        if (! config('owlogs.livewire.enabled', true)) {
            return;
        }

        if (! class_exists(ComponentHookRegistry::class)) {
            return;
        }

        ComponentHookRegistry::register(OwlogsLivewireHook::class);
    }

    /**
     * Listen on Lighthouse's StartExecution so /graphql requests are logged as
     * `POST /graphql — mutation createReport` instead of one opaque endpoint.
     *
     * No-op when nuwave/lighthouse isn't installed.
     */
    private function registerGraphqlHook(): void
    {
        if (! config('owlogs.enabled', true)) {
            return;
        }

        if (! config('owlogs.graphql.enabled', true)) {
            return;
        }

        if (! class_exists(StartExecution::class)) {
            return;
        }

        Event::listen(
            StartExecution::class,
            [OwlogsLighthouseListener::class, 'handle'],
        );
    }

    /**
     * Extract serializable public properties from the job instance.
     */
    private function addJobProperties(JobProcessing $event): void
    {
        $payload = $event->job->payload();
        $serialized = $payload['data']['command'] ?? null;

        // An encrypted job (ShouldBeEncrypted) is not a serialized object:
        // leave it alone, its properties are meant to stay private.
        if (! is_string($serialized) || ! str_starts_with($serialized, 'O:')) {
            return;
        }

        try {
            $command = unserialize($serialized);
        } catch (\Throwable) {
            // E.g. a model deleted since dispatch: the job itself decides
            // what to do (deleteWhenMissingModels), not this listener.
            return;
        }

        if (! is_object($command)) {
            return;
        }

        $skipProperties = [
            'connection', 'queue', 'delay', 'afterCommit', 'middleware',
            'chained', 'chainConnection', 'chainQueue', 'chainCatchCallbacks',
            'backoff', 'maxExceptions', 'timeout', 'failOnTimeout',
            'tries', 'uniqueFor', 'uniqueId', 'deleteWhenMissingModels',
            'job', 'messageGroup', 'deduplicator', 'batchId',
        ];

        $props = [];
        $reflection = new \ReflectionClass($command);

        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $name = $property->getName();

            if (in_array($name, $skipProperties, true) || ! $property->isInitialized($command)) {
                continue;
            }

            $value = $property->getValue($command);

            if (is_scalar($value) || is_null($value) || is_array($value)) {
                $props[$name] = $value;
            }
        }

        if ($props !== []) {
            ContextShim::addHidden('job_props', app(Redactor::class)->redact($props));
        }
    }
}
