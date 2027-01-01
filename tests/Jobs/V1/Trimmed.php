<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V1;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class Trimmed implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $email, public string $extra) {}

    public function handle(): void {}
}
