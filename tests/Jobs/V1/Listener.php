<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V1;

use Illuminate\Contracts\Queue\ShouldQueue;

class Listener implements ShouldQueue
{
    public function handle(Event $event): void {}
}
