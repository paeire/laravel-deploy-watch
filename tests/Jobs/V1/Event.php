<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V1;

class Event
{
    public function __construct(public string $email) {}
}
