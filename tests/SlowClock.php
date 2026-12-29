<?php

namespace Paeire\LaravelDeployWatch\Tests;

class SlowClock extends FakeClock
{
    public function now(): int
    {
        usleep(1_100_000);

        return parent::now();
    }
}
