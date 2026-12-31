<?php

namespace Paeire\LaravelDeployWatch\Queue;

use Paeire\LaravelDeployWatch\Severity;

final readonly class JobProblem
{
    public function __construct(
        public string $code,
        public Severity $severity,
        public string $reason,
    ) {}
}
