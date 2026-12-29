<?php

namespace Paeire\LaravelDeployWatch;

final readonly class Identity
{
    public function __construct(
        public string $app,
        public string $environment,
        public string $server,
    ) {}
}
