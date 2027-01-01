<?php

namespace Paeire\LaravelDeployWatch\Queue;

use RuntimeException;
use Throwable;

final class QueueUnavailable extends RuntimeException
{
    public function __construct(public readonly string $connection, public readonly Throwable $cause)
    {
        parent::__construct($cause->getMessage(), previous: $cause);
    }
}
