<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V2;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class WithModel implements ShouldQueue
{
    use Queueable;

    public function __construct(public ?Order $order) {}

    public function handle(): void {}
}
