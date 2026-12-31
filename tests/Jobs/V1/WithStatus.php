<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V1;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class WithStatus implements ShouldQueue
{
    use Queueable;

    public function __construct(public Status $status) {}

    public function handle(): void {}
}
