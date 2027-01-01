<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V1;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

class PlainHidden implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public function __construct(public string $email) {}

    public function handle(): void {}
}
