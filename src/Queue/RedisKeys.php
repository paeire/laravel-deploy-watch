<?php

namespace Paeire\LaravelDeployWatch\Queue;

use Generator;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisClusterConnection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\Connections\PredisClusterConnection;

final class RedisKeys
{
    public static function isCluster(Connection $redis): bool
    {
        return $redis instanceof PhpRedisClusterConnection || $redis instanceof PredisClusterConnection;
    }

    public static function queues(Connection $redis): array
    {
        if (self::isCluster($redis)) {
            return [];
        }

        $start = self::prefix($redis).'queues:';
        $names = [];

        foreach (self::scan($redis, 'scan', [], ['match' => '*queues:*', 'count' => 1000]) as $key) {
            if (str_starts_with((string) $key, $start)) {
                $names[(string) preg_replace('/:(delayed|reserved|notify)$/D', '', substr((string) $key, strlen($start)))] = true;
            }
        }

        return array_map(strval(...), array_keys($names));
    }

    public static function scan(Connection $redis, string $command, array $arguments, array $options): Generator
    {
        $cursor = $redis instanceof PhpRedisConnection ? null : 0;

        do {
            $result = $redis instanceof PhpRedisConnection
                ? $redis->{$command}(...[...$arguments, $cursor, $options])
                : $redis->command($command, [...$arguments, $cursor, $options]);

            if (! is_array($result)) {
                return;
            }

            [$cursor, $items] = $result;

            yield from $items ?? [];
        } while ((string) $cursor !== '0');
    }

    private static function prefix(Connection $redis): string
    {
        if ($redis instanceof PhpRedisConnection) {
            return (string) $redis->client()->getOption(\Redis::OPT_PREFIX);
        }

        $prefix = $redis->client()->getOptions()->prefix;

        return $prefix === null ? '' : (string) $prefix->getPrefix();
    }
}
