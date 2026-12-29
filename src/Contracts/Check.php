<?php

namespace Paeire\LaravelDeployWatch\Contracts;

use Paeire\LaravelDeployWatch\Snapshot;

interface Check
{
    public function run(Snapshot $snapshot): iterable;
}
