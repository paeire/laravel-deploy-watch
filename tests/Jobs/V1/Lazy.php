<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V1;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class Lazy implements ShouldQueue
{
    use Queueable;

    private string $token;

    public function __construct(public string $email) {}

    public function handle(): void
    {
        $this->token = 'x';
    }
}
