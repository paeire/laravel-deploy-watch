<?php

namespace Paeire\LaravelDeployWatch\Queue;

use Paeire\LaravelDeployWatch\Severity;
use Paeire\LaravelDeployWatch\Support\Text;

final readonly class QueueFinding
{
    public function __construct(
        public string $code,
        public Severity $severity,
        public string $message,
        public ?string $job = null,
        public int $jobs = 0,
        public array $queues = [],
    ) {}

    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'severity' => $this->severity->value,
            'message' => Text::line($this->message, Text::NAME),
            'job' => Text::line($this->job),
            'jobs' => $this->jobs,
            'queues' => array_map(fn (string $queue) => Text::line($queue), $this->queues),
        ];
    }
}
