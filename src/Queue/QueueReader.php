<?php

namespace Paeire\LaravelDeployWatch\Queue;

use Closure;
use Generator;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\NullQueue;
use Illuminate\Queue\RedisQueue;
use Illuminate\Queue\SyncQueue;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Carbon;

class QueueReader
{
    private const PAGE = 100;

    public function __construct(
        private readonly Factory $queues,
        private readonly Repository $config,
    ) {}

    public function exists(string $connection): bool
    {
        return is_array($this->config->get('queue.connections.'.$connection));
    }

    public function defaultConnection(): string
    {
        return (string) $this->config->get('queue.default');
    }

    public function configured(): array
    {
        return array_map(strval(...), array_keys((array) $this->config->get('queue.connections')));
    }

    public function expand(string $connection): array
    {
        $settings = $this->config->get('queue.connections.'.$connection);

        return ($settings['driver'] ?? null) === 'failover'
            ? array_values((array) ($settings['connections'] ?? []))
            : [$connection];
    }

    public function place(string $connection): string
    {
        $queue = $this->queue($connection);

        return $queue instanceof DatabaseQueue
            ? 'database:'.$this->config->get("queue.connections.{$connection}.connection").':'.$this->table($connection)
            : 'redis:'.$this->config->get("queue.connections.{$connection}.connection", 'default');
    }

    public function keepsJobs(string $connection): bool
    {
        $queue = $this->queue($connection);

        return ! $queue instanceof SyncQueue && ! $queue instanceof NullQueue;
    }

    public function supports(string $connection): bool
    {
        $queue = $this->queue($connection);

        return $queue instanceof DatabaseQueue || $queue instanceof RedisQueue;
    }

    public function names(string $connection): array
    {
        $queue = $this->queue($connection);

        return $queue instanceof DatabaseQueue
            ? $queue->getDatabase()->table($this->table($connection))->distinct()->pluck('queue')->map(strval(...))->all()
            : RedisKeys::queues($this->redis($queue));
    }

    public function listsNames(string $connection): bool
    {
        $queue = $this->queue($connection);

        return ! $queue instanceof RedisQueue || ! RedisKeys::isCluster($this->redis($queue));
    }

    public function defaultName(string $connection): string
    {
        return (string) $this->config->get("queue.connections.{$connection}.queue", 'default');
    }

    public function jobs(string $connection, string $name, int $limit): Generator
    {
        $queue = $this->queue($connection);

        return $queue instanceof DatabaseQueue
            ? $this->fromDatabase($queue, $this->table($connection), $name)
            : $this->fromRedis($queue, $name, $limit);
    }

    private function fromDatabase(DatabaseQueue $queue, string $table, string $name): Generator
    {
        $last = 0;

        do {
            $rows = $queue->getDatabase()->table($table)
                ->where('queue', $name)
                ->where('id', '>', $last)
                ->orderBy('id')
                ->limit(self::PAGE)
                ->get(['id', 'payload', 'reserved_at', 'available_at']);

            foreach ($rows as $row) {
                $state = match (true) {
                    $row->reserved_at !== null => 'reserved',
                    $row->available_at > Carbon::now()->getTimestamp() => 'delayed',
                    default => 'waiting',
                };

                yield $state => (string) $row->payload;
                $last = $row->id;
            }
        } while ($rows->count() === self::PAGE);
    }

    private function fromRedis(Queue $queue, string $name, int $limit): Generator
    {
        $redis = $this->redis($queue);
        $key = $this->redisKey($queue, $name);
        $seen = [];

        foreach ($this->entries($redis, $key, $limit) as $state => $payload) {
            $mark = hash('xxh128', $payload, true);

            if (! isset($seen[$mark])) {
                $seen[$mark] = true;

                yield $state => $payload;
            }
        }
    }

    private function entries(Connection $redis, string $key, int $limit): Generator
    {
        $read = 0;

        foreach (['delayed', 'reserved'] as $state) {
            foreach (RedisKeys::scan($redis, 'zscan', [$key.':'.$state], ['count' => self::PAGE]) as $payload => $score) {
                $read++;

                yield $state => (string) $payload;
            }
        }

        $newer = max(0, (int) $redis->command('llen', [$key]) - max(0, $limit - $read));

        yield from $this->waiting($redis, $key, $newer);

        if ($newer > 0) {
            yield from $this->waiting($redis, $key, 0);
        }
    }

    private function waiting(Connection $redis, string $key, int $newer): Generator
    {
        $page = 0;

        do {
            $payloads = $redis->command('lrange', [$key, -$newer - ($page + 1) * self::PAGE, -$newer - $page * self::PAGE - 1]);
            $page++;

            foreach (array_reverse($payloads) as $payload) {
                yield 'waiting' => (string) $payload;
            }
        } while (count($payloads) === self::PAGE);
    }

    private function redis(Queue $queue): Connection
    {
        assert($queue instanceof RedisQueue);

        return $queue->getConnection();
    }

    private function queue(string $connection): Queue
    {
        return $this->queues->connection($connection);
    }

    private function table(string $connection): string
    {
        return (string) $this->config->get("queue.connections.{$connection}.table", 'jobs');
    }

    private function redisKey(object $queue, string $name): string
    {
        return method_exists($queue, 'getQueueRedisKey')
            ? Closure::bind(fn (string $method) => $this->{$method}($name), $queue, $queue)('getQueueRedisKey')
            : $queue->getQueue($name);
    }
}
