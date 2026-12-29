<?php

namespace Paeire\LaravelDeployWatch\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Carbon;
use Paeire\LaravelDeployWatch\Contracts\Clock;

class DatabaseClock implements Clock
{
    public function __construct(private readonly Connection $connection) {}

    public function now(): int
    {
        $expression = match ($this->connection->getDriverName()) {
            'pgsql' => 'floor(extract(epoch from clock_timestamp()))',
            'sqlite' => "strftime('%s', 'now')",
            'sqlsrv' => "datediff_big(second, '1970-01-01', sysutcdatetime())",
            default => $this->connection instanceof MySqlConnection ? 'unix_timestamp()' : null,
        };

        if ($expression === null) {
            return Carbon::now()->getTimestamp();
        }

        return (int) $this->connection->scalar("select {$expression}");
    }
}
