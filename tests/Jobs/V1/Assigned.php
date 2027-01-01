<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V1;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class Assigned implements ShouldQueue
{
    use Queueable;

    public string $email;

    public string $label;

    public function __construct(string $email)
    {
        $this->email = $email;
        $this->label = "{$email}!";

        if ($email === 'none') {
            $this->optional = 'x';
        }
    }

    public string $optional;

    public function handle(): void {}
}
