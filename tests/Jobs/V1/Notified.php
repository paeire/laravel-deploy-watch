<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V1;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class Notified extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $email) {}

    public function via(): array
    {
        return ['mail'];
    }
}
