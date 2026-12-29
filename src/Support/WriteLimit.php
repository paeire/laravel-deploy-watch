<?php

namespace Paeire\LaravelDeployWatch\Support;

use Illuminate\Database\Connection;

class WriteLimit
{
    public function __construct(
        private readonly Connection $connection,
        private readonly int $seconds,
    ) {}

    public function run(callable $callback): void
    {
        if ($this->seconds === 0 || $this->connection->transactionLevel() > 0) {
            $callback();

            return;
        }

        match ($this->connection->getDriverName()) {
            'pgsql' => $this->onPostgres($callback),
            'mysql', 'mariadb' => $this->onMySql($callback),
            'sqlite' => $this->onSqlite($callback),
            default => $callback(),
        };
    }

    private function onPostgres(callable $callback): void
    {
        $this->connection->transaction(function () use ($callback) {
            $limit = $this->seconds.'s';
            $this->connection->select(
                "select set_config('lock_timeout', ?, true), set_config('statement_timeout', ?, true)",
                [$limit, $limit],
                false,
            );
            $callback();
        });
    }

    private function onMySql(callable $callback): void
    {
        $previous = $this->connection->selectOne(
            'select @@session.innodb_lock_wait_timeout as row_wait, @@session.lock_wait_timeout as table_wait', [], false,
        );
        $this->waitOnMySql($this->seconds, $this->seconds);

        try {
            $callback();
        } finally {
            $this->waitOnMySql((int) $previous->row_wait, (int) $previous->table_wait);
        }
    }

    private function waitOnMySql(int $row, int $table): void
    {
        $this->connection->statement("set session innodb_lock_wait_timeout = {$row}, session lock_wait_timeout = {$table}");
    }

    private function onSqlite(callable $callback): void
    {
        $previous = (int) $this->connection->scalar('pragma busy_timeout', [], false);
        $this->connection->unprepared('pragma busy_timeout = '.($this->seconds * 1000));

        try {
            $callback();
        } finally {
            $this->connection->unprepared("pragma busy_timeout = {$previous}");
        }
    }
}
