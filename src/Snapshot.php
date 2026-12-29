<?php

namespace Paeire\LaravelDeployWatch;

use Illuminate\Support\Collection;

final readonly class Snapshot
{
    public function __construct(
        public Collection $processes,
        public Collection $deployments,
        public Collection $targets,
        public array $expected,
        public ?string $version,
        public int $now,
        public int $deploymentTimeout,
    ) {}
}
