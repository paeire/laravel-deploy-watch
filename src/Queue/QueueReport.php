<?php

namespace Paeire\LaravelDeployWatch\Queue;

use Illuminate\Support\Collection;
use Paeire\LaravelDeployWatch\Severity;
use Paeire\LaravelDeployWatch\Support\Text;

final readonly class QueueReport
{
    public const SCHEMA = 1;

    public function __construct(
        public Collection $queues,
        public Collection $findings,
        public array $skipped = [],
    ) {}

    public function passes(bool $strict = false): bool
    {
        return $strict
            ? $this->findings->isEmpty()
            : ! $this->findings->contains(fn (QueueFinding $finding) => $finding->severity === Severity::Error);
    }

    public function checked(): int
    {
        return (int) $this->queues->sum(fn (QueueSummary $queue) => $queue->checked());
    }

    public function isComplete(): bool
    {
        return $this->skipped === [] && ! $this->findings->contains(fn (QueueFinding $finding) => $finding->job === null || str_ends_with($finding->code, '_not_checked'));
    }

    public function toArray(bool $strict = false): array
    {
        return [
            'schema' => self::SCHEMA,
            'passes' => $this->passes($strict),
            'complete' => $this->isComplete(),
            'jobs' => $this->checked(),
            'skipped' => array_map(fn (string $connection) => Text::line($connection), $this->skipped),
            'queues' => $this->queues->map(fn (QueueSummary $queue) => $queue->toArray())->values()->all(),
            'findings' => $this->findings->map(fn (QueueFinding $finding) => $finding->toArray())->values()->all(),
        ];
    }
}
