<?php

namespace Paeire\LaravelDeployWatch;

use Illuminate\Support\Collection;
use Paeire\LaravelDeployWatch\Contracts\Check;
use Paeire\LaravelDeployWatch\Support\RestartSignal;

class Inspector
{
    public function __construct(
        private readonly Store $store,
        private readonly RestartSignal $signal,
        private readonly iterable $checks,
        private readonly int $silentAfter,
        private readonly int $grace,
        private readonly array $busyTolerance,
        private readonly int $deploymentTimeout,
    ) {}

    public function inspect(array $expected = ['*' => 1], array $servers = [], ?string $version = null, string $home = ''): Report
    {
        $now = $this->store->now();
        $signal = $this->signal->read();
        $rows = $this->store->processes()
            ->when($servers !== [], fn (Collection $rows) => $rows->whereInStrict('server', $servers))
            ->values();
        $deployments = $this->store->history([...$rows->pluck('server'), ...$servers, $home]);

        $processes = $rows
            ->reject(fn (object $row) => $this->isGone($row, $rows, $deployments, $now))
            ->map(fn (object $row) => $this->evaluate($row, $deployments, $signal, $now))
            ->values();

        $snapshot = new Snapshot(
            $processes,
            $servers === [] ? $deployments : $deployments->whereInStrict('server', $servers)->values(),
            $this->targets($servers, $home, $deployments),
            $expected,
            $version,
            $now,
            $this->deploymentTimeout,
        );

        $findings = collect($this->checks)->flatMap(fn (Check $check) => collect($check->run($snapshot)))->values();

        return new Report($snapshot, $findings);
    }

    private function targets(array $servers, string $home, Collection $deployments): Collection
    {
        return $servers === []
            ? collect([$home => $this->deploymentsFor($home, $deployments)->first()])
            : collect($servers)->mapWithKeys(fn (string $server) => [$server => $deployments->whereStrict('server', $server)->first()]);
    }

    private function isGone(object $row, Collection $rows, Collection $deployments, int $now): bool
    {
        if (! $this->isSilent($row, $now)) {
            return false;
        }

        $reference = $this->reference($this->deploymentsFor($row->server, $deployments));

        if ($reference !== null && $row->busy_since === null && $row->seen_at + $this->silentAfter < $reference->restart_requested_at) {
            return true;
        }

        return $rows->contains(fn (object $other) => $other->server === $row->server
            && $other->connection === $row->connection
            && $other->name === $row->name
            && $other->started_at > $row->seen_at
            && ! $this->isSilent($other, $now));
    }

    private function evaluate(object $row, Collection $deployments, ?int $signal, int $now): WatchedProcess
    {
        $own = $this->deploymentsFor($row->server, $deployments);
        $reference = $this->reference($own);

        [$state, $reason] = $this->judge($row, $own, $reference, $signal, $now);

        return new WatchedProcess(
            $row->id,
            $row->server,
            $row->type,
            $row->connection,
            $row->name,
            $row->version,
            $reference?->version,
            $state,
            $reason,
            (int) $row->started_at,
            (int) $row->seen_at,
            $row->busy_since === null ? null : (int) $row->busy_since,
        );
    }

    private function judge(object $row, Collection $own, ?object $reference, ?int $signal, int $now): array
    {
        if ($this->isSilent($row, $now)) {
            $silence = $now - $row->seen_at;

            return [ProcessState::Silent, $row->busy_since === null
                ? "no signal for {$silence} seconds and it did not stop cleanly."
                : "it has been on the same job for {$silence} seconds, longer than its queue allows."];
        }

        if ($reference === null) {
            return [ProcessState::Unknown, 'there is no deployment to compare with yet. Run deploy-watch:start and deploy-watch:finish when you deploy.'];
        }

        if ($row->version === null) {
            return [ProcessState::Unknown, 'its version could not be resolved. Set DEPLOY_WATCH_VERSION or add a REVISION file.'];
        }

        if ($this->acceptedVersions($own, $reference)->containsStrict($row->version)) {
            return [ProcessState::Current, null];
        }

        $summary = "it runs [{$row->version}] instead of [{$reference->version}]";

        if ($this->failedVersions($own, $reference)->containsStrict($row->version)) {
            return [ProcessState::Outdated, "{$summary}, and the deployment of [{$row->version}] failed. Deploy again or go back to [{$reference->version}]."];
        }

        if ($this->startedAfterRestart($row, $reference, $signal)) {
            return [ProcessState::OldImage, "{$summary} even though it started after the restart. Its image or release directory is old."];
        }

        if ($row->busy_since !== null && $now - $reference->restart_requested_at <= $this->grace) {
            return [ProcessState::Finishing, "{$summary} because it is still finishing a job."];
        }

        return [ProcessState::Outdated, "{$summary}. {$this->cause($row, $reference, $signal)}"];
    }

    private function startedAfterRestart(object $row, object $reference, ?int $signal): bool
    {
        if ($row->started_at > $reference->restart_requested_at) {
            return true;
        }

        $facts = json_decode((string) $row->facts, true);

        return $signal !== null
            && $signal >= $reference->started_at
            && ($facts['boot_signal'] ?? null) === $signal;
    }

    private function cause(object $row, object $reference, ?int $signal): string
    {
        if ($row->busy_since !== null) {
            return 'It is still on a job and the grace period is over.';
        }

        if ($signal === null || $signal < $reference->started_at) {
            return 'No restart signal has been sent since the deployment started. Run queue:restart or horizon:terminate.';
        }

        if ((int) $row->restart_signal !== $signal) {
            return 'It does not see the latest restart signal. Check that it uses the same cache store and prefix.';
        }

        return 'It has not restarted. Send the restart signal again and check its process manager.';
    }

    private function deploymentsFor(string $server, Collection $deployments): Collection
    {
        $own = $deployments->whereStrict('server', $server)->values();

        return $own->isEmpty() ? $deployments : $own;
    }

    private function reference(Collection $own): ?object
    {
        return $own->first(fn (object $deployment) => $deployment->restarts_workers && $deployment->restart_requested_at !== null);
    }

    private function acceptedVersions(Collection $own, object $reference): Collection
    {
        return $this->since($own, $reference)
            ->reject(fn (object $deployment) => $deployment->status === DeploymentStatus::Failed->value)
            ->push($reference)
            ->pluck('version');
    }

    private function failedVersions(Collection $own, object $reference): Collection
    {
        return $this->since($own, $reference)
            ->filter(fn (object $deployment) => $deployment->status === DeploymentStatus::Failed->value)
            ->pluck('version');
    }

    private function since(Collection $own, object $reference): Collection
    {
        return $own->takeUntil(fn (object $deployment) => $deployment->id === $reference->id);
    }

    private function isSilent(object $row, int $now): bool
    {
        return $now - $row->seen_at > ($row->busy_since === null ? $this->silentAfter : $this->toleranceFor($row));
    }

    private function toleranceFor(object $row): int
    {
        $configured = array_filter(array_map(
            fn (string $queue) => $this->busyTolerance['queues'][trim($queue)] ?? null,
            explode(',', $row->name),
        ), is_numeric(...));

        if ($configured !== []) {
            return (int) max($configured);
        }

        return $row->busy_timeout === null
            ? (int) $this->busyTolerance['default']
            : $row->busy_timeout + $this->silentAfter;
    }
}
