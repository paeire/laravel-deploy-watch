<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V1;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class Nested implements ShouldQueue
{
    use Queueable;

    public function __construct(public array $lines) {}

    public function handle(): void {}
}
