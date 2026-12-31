<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V2;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class OtherModel implements ShouldQueue
{
    use Queueable;

    public function __construct(public ?Invoice $order) {}

    public function handle(): void {}
}
