<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V2;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

class Strict implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public function __construct(public int $order) {}

    public function handle(): void {}
}
