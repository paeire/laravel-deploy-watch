<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V1;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class Renamed implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $email) {}

    public function handle(): void {}
}
