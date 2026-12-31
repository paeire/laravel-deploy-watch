<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V2;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class Renamed implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $address) {}

    public function handle(): void {}
}
