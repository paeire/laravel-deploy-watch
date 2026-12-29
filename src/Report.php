<?php

namespace Paeire\LaravelDeployWatch;

use Illuminate\Support\Collection;

final readonly class Report
{
    public const SCHEMA = 1;

    public function __construct(
        public Snapshot $snapshot,
        public Collection $findings,
    ) {}

    public function passes(bool $strict = false): bool
    {
        return $strict
            ? $this->findings->isEmpty()
            : ! $this->findings->contains(fn (Finding $finding) => $finding->severity === Severity::Error);
    }

    public function hasFinishingWorkers(): bool
    {
        return $this->snapshot->processes->contains(fn (WatchedProcess $process) => $process->state === ProcessState::Finishing);
    }

    public function toArray(bool $strict = false): array
    {
        return [
            'schema' => self::SCHEMA,
            'passes' => $this->passes($strict),
            'checked_at' => $this->snapshot->now,
            'processes' => $this->snapshot->processes->map(fn (WatchedProcess $process) => $process->toArray())->values()->all(),
            'findings' => $this->findings->map(fn (Finding $finding) => $finding->toArray())->values()->all(),
        ];
    }
}
