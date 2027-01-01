<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V2;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class Extended implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $email, public ?string $note = null) {}

    public function handle(): void {}
}
