<?php

namespace Paeire\LaravelDeployWatch\Contracts;

interface ResolvesVersion
{
    public function resolve(): ?string;
}
