<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V2;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class Retyped implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $order) {}

    public function handle(): void {}
}
