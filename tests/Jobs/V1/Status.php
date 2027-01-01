<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V1;

enum Status: string
{
    case Paid = 'paid';
    case Late = 'late';
}
