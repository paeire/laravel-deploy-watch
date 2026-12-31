<?php

namespace Paeire\LaravelDeployWatch;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Paeire\LaravelDeployWatch\Contracts\Clock;
use Paeire\LaravelDeployWatch\Support\Text;

class Store
{
    private const HISTORY_LIMIT = 500;

    private const SERVER_HISTORY_LIMIT = 50;

    public function __construct(
        private readonly Connection $connection,
        private readonly Identity $identity,
        private readonly Clock $clock,
        private readonly int $joinWindow,
        private readonly int $deploymentTimeout,
    ) {}

    public function now(): int
    {
        return $this->clock->now();
    }

    public function startDeployment(string $server, string $version, bool $restartsWorkers, bool $rollback, array $meta = []): string
    {
        $now = $this->now();

        return $this->connection->transaction(function () use ($server, $version, $restartsWorkers, $rollback, $meta, $now) {
            $rollsBack = $rollback ? $this->deploymentToRollBack($server, $version) : null;
            $key = hash('sha256', json_encode([
                $this->identity->app, $this->identity->environment, $version, $restartsWorkers, $rollsBack,
            ], JSON_THROW_ON_ERROR));

            $this->releaseJoinKey($key, $server, $now);
            $id = $this->joinDeployment($key, [
                'version' => $version,
                'restarts_workers' => $restartsWorkers,
                'rolls_back_id' => $rollsBack,
                'meta' => $meta === [] ? null : json_encode($meta, JSON_THROW_ON_ERROR),
                'started_at' => $now,
            ]);

            $this->servers()->updateOrInsert(['deployment_id' => $id, 'server' => $server], [
                'status' => DeploymentStatus::Running->value,
                'failed_step' => null,
                'restart_requested_at' => null,
                'started_at' => $now,
                'finished_at' => null,
            ]);

            return $id;
        }, 3);
    }

    public function finishDeployment(string $server, ?string $failedStep = null, bool $failed = false): ?object
    {
        $open = $this->openDeployment($server);

        if ($open === null) {
            return null;
        }

        $now = $this->now();
        $status = $failed ? DeploymentStatus::Failed : DeploymentStatus::Succeeded;

        $this->servers()->where('id', $open->id)->update([
            'status' => $status->value,
            'failed_step' => $failedStep,
            'restart_requested_at' => $open->restart_requested_at ?? ($open->restarts_workers && ! $failed ? $now : null),
            'finished_at' => $now,
        ]);

        $this->closeDeployment($open->deployment_id, $now);

        if (! $failed && $open->rolls_back_id !== null) {
            $this->deployments()->where('id', $open->rolls_back_id)->update(['status' => DeploymentStatus::RolledBack->value]);
        }

        $open->status = $status->value;

        return $open;
    }

    public function requestRestart(string $server): void
    {
        $open = $this->openDeployment($server);

        if ($open === null || ! $open->restarts_workers) {
            return;
        }

        $this->servers()->where('id', $open->id)->update(['restart_requested_at' => $this->now()]);
    }

    public function history(array $servers = []): Collection
    {
        $recent = $this->recentDeployments($this->serverDeployments(), self::HISTORY_LIMIT);
        $missing = array_diff(array_unique($servers), $recent->pluck('server')->all());

        return collect($missing)
            ->flatMap(fn (string $server) => $this->recentDeployments(
                $this->serverDeployments()->where('servers.server', $server),
                self::SERVER_HISTORY_LIMIT,
            ))
            ->prepend($recent)
            ->flatten(1)
            ->values();
    }

    public function prune(int $before): int
    {
        $keep = $this->deploymentsInUse();
        $deleted = 0;

        $this->deployments()
            ->where('app', $this->identity->app)
            ->where('environment', $this->identity->environment)
            ->where('started_at', '<', $before)
            ->pluck('id')
            ->reject(fn (string $id) => isset($keep[$id]))
            ->chunk(500)
            ->each(function (Collection $ids) use (&$deleted) {
                $this->servers()->whereIn('deployment_id', $ids)->delete();
                $deleted += $this->deployments()->whereIn('id', $ids)->delete();
            });

        return $deleted;
    }

    public function saveProcess(string $id, array $values): void
    {
        $row = [
            'id' => $id,
            'app' => $this->identity->app,
            'environment' => $this->identity->environment,
            ...$values,
        ];

        $this->table('processes')->upsert([$row], ['id'], ['restart_signal', 'seen_at', 'busy_since', 'busy_timeout']);
    }

    public function forgetProcess(string $id): void
    {
        $this->table('processes')->where('id', $id)->delete();
    }

    public function forgetPredecessors(string $server, string $host, int $pid): void
    {
        $ids = $this->ownProcesses()->where('server', $server)->get(['id', 'facts'])
            ->filter(function (object $row) use ($host, $pid) {
                $facts = json_decode((string) $row->facts, true);

                return ($facts['host'] ?? null) === $host && ($facts['pid'] ?? null) === $pid;
            })
            ->pluck('id');

        if ($ids->isNotEmpty()) {
            $this->table('processes')->whereIn('id', $ids)->delete();
        }
    }

    public function forgetProcessesUnseenSince(int $time): void
    {
        $this->ownProcesses()->where('seen_at', '<', $time)->delete();
    }

    public function queueNames(): array
    {
        return $this->ownProcesses()->whereNotNull('connection')->distinct()->get(['connection', 'name'])
            ->groupBy('connection')
            ->map(fn (Collection $rows) => $rows
                ->flatMap(fn (object $row) => array_map(trim(...), explode(',', $row->name)))
                ->filter()->unique()->values()->all())
            ->all();
    }

    public function processes(): Collection
    {
        return $this->ownProcesses()->orderBy('server')->orderBy('name')->orderBy('started_at')->orderBy('id')->get()
            ->map($this->cleaned(...));
    }

    private function recentDeployments(Builder $query, int $limit): Collection
    {
        return $query
            ->orderByDesc('servers.started_at')
            ->orderByDesc('servers.id')
            ->limit($limit)
            ->get(['servers.*', 'deployments.version', 'deployments.restarts_workers', 'deployments.rolls_back_id'])
            ->map($this->cleaned(...));
    }

    private function deploymentsInUse(): array
    {
        $candidates = [];
        $settled = [];

        $rows = $this->serverDeployments()
            ->orderByDesc('servers.started_at')
            ->orderByDesc('servers.id')
            ->select(['servers.deployment_id', 'servers.server', 'servers.restart_requested_at', 'deployments.restarts_workers'])
            ->cursor();

        foreach ($rows as $row) {
            if (isset($settled[$row->server])) {
                continue;
            }

            $candidates[$row->server][] = $row->deployment_id;

            if ($row->restarts_workers && $row->restart_requested_at !== null) {
                $settled[$row->server] = true;
            }
        }

        $keep = [];

        foreach ($candidates as $server => $ids) {
            $keep += array_fill_keys(isset($settled[$server]) ? $ids : [$ids[0]], true);
        }

        return $keep;
    }

    private function cleaned(object $row): object
    {
        foreach (['server', 'connection', 'version', 'failed_step'] as $column) {
            if (isset($row->{$column})) {
                $row->{$column} = Text::line($row->{$column});
            }
        }

        $row->server ??= '';

        if (property_exists($row, 'name')) {
            $row->name = Text::line($row->name, Text::NAME) ?? '';
        }

        return $row;
    }

    private function joinDeployment(string $key, array $values): string
    {
        $this->deployments()->upsert([[
            'id' => (string) Str::uuid7(),
            'app' => $this->identity->app,
            'environment' => $this->identity->environment,
            'status' => DeploymentStatus::Running->value,
            'join_key' => $key,
            'finished_at' => null,
            ...$values,
        ]], ['join_key'], ['status', 'finished_at']);

        return $this->deployments()->where('join_key', $key)->lockForUpdate()->value('id');
    }

    private function openDeployment(string $server): ?object
    {
        return $this->serverDeployments()
            ->where('servers.server', $server)
            ->where('servers.status', DeploymentStatus::Running->value)
            ->orderByDesc('servers.started_at')
            ->orderByDesc('servers.id')
            ->first(['servers.*', 'deployments.version', 'deployments.restarts_workers', 'deployments.rolls_back_id']);
    }

    private function closeDeployment(string $id, int $now): void
    {
        $statuses = $this->servers()->where('deployment_id', $id)->pluck('status');

        if ($statuses->contains(DeploymentStatus::Running->value)) {
            return;
        }

        $failed = $statuses->contains(DeploymentStatus::Failed->value);

        $this->deployments()->where('id', $id)->update([
            'status' => $failed ? DeploymentStatus::Failed->value : DeploymentStatus::Succeeded->value,
            'finished_at' => $now,
        ]);
    }

    private function releaseJoinKey(string $key, string $server, int $now): void
    {
        $candidate = $this->deployments()->where('join_key', $key)->first();

        if ($candidate === null) {
            return;
        }

        $own = $this->servers()->where('deployment_id', $candidate->id)->where('server', $server)->first();
        $expired = $candidate->finished_at === null
            ? $now - $candidate->started_at > $this->deploymentTimeout
            : $now - $candidate->finished_at > $this->joinWindow;

        if ($expired || ($own !== null && $own->status !== DeploymentStatus::Running->value)) {
            $this->deployments()->where('id', $candidate->id)->update(['join_key' => null]);
        }
    }

    private function deploymentToRollBack(string $server, string $version): ?string
    {
        return $this->serverDeployments()
            ->where('servers.server', $server)
            ->where('deployments.version', '!=', $version)
            ->orderByDesc('servers.started_at')
            ->orderByDesc('servers.id')
            ->value('deployments.id');
    }

    private function serverDeployments(): Builder
    {
        return $this->connection->table('deploy_watch_deployment_servers as servers')
            ->join('deploy_watch_deployments as deployments', 'deployments.id', '=', 'servers.deployment_id')
            ->where('deployments.app', $this->identity->app)
            ->where('deployments.environment', $this->identity->environment);
    }

    private function ownProcesses(): Builder
    {
        return $this->table('processes')
            ->where('app', $this->identity->app)
            ->where('environment', $this->identity->environment);
    }

    private function deployments(): Builder
    {
        return $this->table('deployments');
    }

    private function servers(): Builder
    {
        return $this->table('deployment_servers');
    }

    private function table(string $name): Builder
    {
        return $this->connection->table('deploy_watch_'.$name);
    }
}
