<?php

namespace Paeire\LaravelDeployWatch\Queue;

final class ReadBudget
{
    public const BYTES = 16777216;

    private const VALUES = 100000;

    private const NESTED = 20;

    private int $bytes = 0;

    private int $values = 0;

    private int $nested = 0;

    public function open(string $data): void
    {
        $this->bytes += strlen($data);
        $this->nested++;
        $this->verify();
    }

    public function close(): void
    {
        $this->nested--;
    }

    public function spend(): void
    {
        $this->values++;
        $this->verify();
    }

    private function verify(): void
    {
        if ($this->bytes > self::BYTES || $this->values > self::VALUES || $this->nested > self::NESTED) {
            throw new JobTooLarge;
        }
    }
}
