<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V2;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

class PlainHidden implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public function __construct(private string $email) {}

    public function handle(): void {}
}
