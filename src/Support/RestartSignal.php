<?php

namespace Paeire\LaravelDeployWatch\Support;

use Illuminate\Contracts\Cache\Factory;
use Throwable;

class RestartSignal
{
    public function __construct(private readonly Factory $cache) {}

    public function read(): ?int
    {
        try {
            $signal = $this->cache->store()->get('illuminate:queue:restart');
        } catch (Throwable) {
            return null;
        }

        return is_numeric($signal) ? (int) $signal : null;
    }
}
