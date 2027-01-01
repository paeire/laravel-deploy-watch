<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V1;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class Booby implements ShouldQueue
{
    use Queueable;

    public static array $calls = [];

    public function __construct(public string $email)
    {
        self::$calls[] = 'construct';
    }

    public function __wakeup(): void
    {
        self::$calls[] = 'wakeup';
    }

    public function handle(): void
    {
        self::$calls[] = 'handle';
    }

    public function __destruct()
    {
        self::$calls[] = 'destruct';
    }
}
