<?php

namespace Paeire\LaravelDeployWatch\Tests;

use Illuminate\Support\Carbon;
use Paeire\LaravelDeployWatch\Contracts\Clock;

class FakeClock implements Clock
{
    public static int $skew = 0;

    public static int $calls = 0;

    public function now(): int
    {
        self::$calls++;

        return Carbon::now()->getTimestamp() + self::$skew;
    }
}
