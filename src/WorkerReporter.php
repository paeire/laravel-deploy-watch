<?php

namespace Paeire\LaravelDeployWatch;

use Illuminate\Queue\Events\JobPopped;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Paeire\LaravelDeployWatch\Contracts\ResolvesVersion;
use Paeire\LaravelDeployWatch\Support\RestartSignal;
use Paeire\LaravelDeployWatch\Support\Text;
use Paeire\LaravelDeployWatch\Support\WriteLimit;
use Throwable;

class WorkerReporter
{
    private const WRITE_INTERVAL = 5;

    private const SLOW_WRITE_SECONDS = 1.0;

    private const LONGEST_PAUSE = 300;

    private ?string $id = null;

    private array $process = [];

    private bool $registered = false;

    private int $offset = 0;

    private int $attemptedAt = 0;

    private int $failures = 0;

    private bool $isSlow = false;

    private int $timeout = 0;

    public function __construct(
        private readonly Store $store,
        private readonly ResolvesVersion $versions,
        private readonly RestartSignal $signal,
        private readonly Identity $identity,
        private readonly string $laravel,
        private readonly WriteLimit $limit,
        private readonly int $heartbeat,
        private readonly int $silentAfter,
        private readonly int $forgetAfter,
    ) {}

    public function starting(WorkerStarting $event): void
    {
        $this->quietly(function () use ($event) {
            $this->id = (string) Str::uuid7();
            $this->registered = false;
            $this->offset = 0;
            $this->failures = 0;
            $this->isSlow = false;
            $signal = $this->signal->read();
            $this->timeout = (int) $event->workerOptions->timeout;
            $this->process = [
                'server' => $this->identity->server,
                'type' => 'worker',
                'connection' => Text::line($event->connectionName),
                'name' => Text::line($event->queue, Text::NAME) ?? 'default',
                'version' => $this->version(),
                'facts' => json_encode([
                    'v' => 1,
                    'host' => gethostname() ?: null,
                    'pid' => getmypid() ?: null,
                    'php' => PHP_VERSION,
                    'laravel' => $this->laravel,
                    'boot_signal' => $signal,
                ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
                'restart_signal' => $signal,
                'started_at' => $this->now(),
                'busy_since' => null,
                'busy_timeout' => null,
            ];

            $this->report();
        });
    }

    public function looping(Looping $event): void
    {
        if ($this->id === null) {
            return;
        }

        $elapsed = $this->clock() - $this->attemptedAt;
        $wasBusy = $this->process['busy_since'] !== null;

        if ($elapsed >= $this->pause() || ($this->failures === 0 && ! $this->isSlow && $wasBusy && $elapsed >= self::WRITE_INTERVAL)) {
            $this->process['busy_since'] = null;
            $this->process['busy_timeout'] = null;
            $this->process['restart_signal'] = $this->signal->read();
            $this->report();
        }
    }

    public function popped(JobPopped $event): void
    {
        if ($this->id === null || $event->job === null) {
            return;
        }

        $timeout = $this->timeoutOf($event);
        $isCovered = $this->process['busy_since'] !== null
            && ($this->process['busy_timeout'] === null || ($timeout !== null && $timeout <= $this->process['busy_timeout']));

        if ($isCovered) {
            return;
        }

        $this->process['busy_since'] ??= $this->now();
        $this->process['busy_timeout'] = $timeout;

        if ($this->failures === 0 || $this->clock() - $this->attemptedAt >= $this->pause()) {
            $this->report();
        }
    }

    public function timedOut(): void
    {
        $this->id = null;
    }

    public function stopping(): void
    {
        if ($this->id === null) {
            return;
        }

        $id = $this->id;
        $this->id = null;

        if ($this->failures > 0) {
            return;
        }

        $this->quietly(fn () => $this->limit->run(fn () => $this->store->forgetProcess($id)));
    }

    private function report(): void
    {
        $startedAt = hrtime(true);

        $succeeded = $this->quietly(fn () => $this->limit->run(function () {
            if (! $this->registered) {
                $this->register();
            }

            $this->store->saveProcess((string) $this->id, [
                ...$this->process,
                'seen_at' => $this->now(),
            ]);
        }));

        $this->registered = $this->registered || $succeeded;

        $this->isSlow = (hrtime(true) - $startedAt) / 1e9 > self::SLOW_WRITE_SECONDS;
        $this->failures = $succeeded ? 0 : $this->failures + 1;
        $this->attemptedAt = $this->clock();
    }

    private function pause(): int
    {
        if ($this->failures > 0) {
            return max($this->heartbeat, min(self::LONGEST_PAUSE, $this->heartbeat * 2 ** min($this->failures, 10)));
        }

        return $this->isSlow
            ? max($this->heartbeat, min(2 * $this->heartbeat, intdiv($this->silentAfter, 2)))
            : $this->heartbeat;
    }

    private function timeoutOf(JobPopped $event): ?int
    {
        if (! extension_loaded('pcntl')) {
            return null;
        }

        $timeout = (int) ($event->job->timeout() ?? $this->timeout);

        return $timeout > 0 ? $timeout : null;
    }

    private function register(): void
    {
        $offset = $this->store->now() - $this->clock();
        $this->process['started_at'] += $offset - $this->offset;
        $this->process['busy_since'] = $this->process['busy_since'] === null ? null : $this->process['busy_since'] + $offset - $this->offset;
        $this->offset = $offset;

        $this->store->forgetProcessesUnseenSince($this->now() - $this->forgetAfter);

        $host = gethostname();
        $pid = getmypid();

        if ($host !== false && $pid !== false) {
            $this->store->forgetPredecessors($this->identity->server, $host, $pid);
        }

    }

    private function version(): ?string
    {
        try {
            return Text::line($this->versions->resolve());
        } catch (Throwable) {
            return null;
        }
    }

    private function quietly(callable $callback): bool
    {
        try {
            $callback();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function now(): int
    {
        return $this->clock() + $this->offset;
    }

    private function clock(): int
    {
        return Carbon::now()->getTimestamp();
    }
}
