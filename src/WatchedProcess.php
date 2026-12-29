<?php

namespace Paeire\LaravelDeployWatch;

final readonly class WatchedProcess
{
    public function __construct(
        public string $id,
        public string $server,
        public string $type,
        public ?string $connection,
        public string $name,
        public ?string $version,
        public ?string $expectedVersion,
        public ProcessState $state,
        public ?string $reason,
        public int $startedAt,
        public int $seenAt,
        public ?int $busySince,
    ) {}

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'server' => $this->server,
            'type' => $this->type,
            'connection' => $this->connection,
            'name' => $this->name,
            'version' => $this->version,
            'expected_version' => $this->expectedVersion,
            'state' => $this->state->value,
            'reason' => $this->reason,
            'started_at' => $this->startedAt,
            'seen_at' => $this->seenAt,
            'busy_since' => $this->busySince,
        ];
    }
}
