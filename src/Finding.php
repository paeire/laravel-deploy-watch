<?php

namespace Paeire\LaravelDeployWatch;

final readonly class Finding
{
    public function __construct(
        public string $code,
        public Severity $severity,
        public string $message,
        public ?string $server = null,
        public ?string $process = null,
    ) {}

    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'severity' => $this->severity->value,
            'message' => $this->message,
            'server' => $this->server,
            'process' => $this->process,
        ];
    }
}
