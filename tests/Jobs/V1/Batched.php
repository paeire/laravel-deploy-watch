<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V1;

use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class Batched implements ShouldQueue
{
    use Batchable, Queueable;

    public function __construct(public string $email) {}

    public function handle(): void {}
}
