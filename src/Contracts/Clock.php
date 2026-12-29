<?php

namespace Paeire\LaravelDeployWatch\Contracts;

interface Clock
{
    public function now(): int;
}
