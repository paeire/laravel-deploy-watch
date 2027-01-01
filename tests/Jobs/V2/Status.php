<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V2;

enum Status: string
{
    case Paid = 'paid';

    public const FIRST = self::Paid;
}
