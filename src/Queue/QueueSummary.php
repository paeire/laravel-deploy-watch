<?php

namespace Paeire\LaravelDeployWatch\Queue;

use Paeire\LaravelDeployWatch\Support\Text;

final class QueueSummary
{
    public array $counts = ['waiting' => 0, 'delayed' => 0, 'reserved' => 0];

    public int $failing = 0;

    public int $ignored = 0;

    public bool $complete = true;

    public function __construct(
        public readonly string $connection,
        public readonly string $queue,
    ) {}

    public function name(): string
    {
        return "{$this->connection}:{$this->queue}";
    }

    public function checked(): int
    {
        return array_sum($this->counts);
    }

    public function toArray(): array
    {
        return [
            'connection' => Text::line($this->connection),
            'queue' => Text::line($this->queue),
            ...$this->counts,
            'failing' => $this->failing,
            'ignored' => $this->ignored,
            'complete' => $this->complete,
        ];
    }
}
