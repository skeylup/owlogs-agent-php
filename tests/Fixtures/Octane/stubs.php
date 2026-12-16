<?php

/**
 * Stand-ins for Laravel Octane's events and facade, declared only when the
 * package is absent: the provider only needs their names.
 */

namespace Laravel\Octane\Events {
    if (! class_exists(RequestTerminated::class)) {
        class RequestTerminated {}

        class RequestReceived {}

        class TaskTerminated {}

        class WorkerStarting {}

        class WorkerStopping {}
    }
}

namespace Laravel\Octane\Facades {
    if (! class_exists(Octane::class)) {
        class Octane
        {
            /** @var array<string, callable> */
            public static array $ticks = [];

            public static function tick(string $name, callable $callback): object
            {
                self::$ticks[$name] = $callback;

                return new class
                {
                    public function seconds(int $seconds): self
                    {
                        return $this;
                    }

                    public function immediate(): self
                    {
                        return $this;
                    }
                };
            }
        }
    }
}
