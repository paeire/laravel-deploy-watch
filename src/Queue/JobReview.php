<?php

namespace Paeire\LaravelDeployWatch\Queue;

final readonly class JobReview
{
    public function __construct(
        public string $job,
        public array $problems = [],
        public bool $ignored = false,
    ) {}
}
