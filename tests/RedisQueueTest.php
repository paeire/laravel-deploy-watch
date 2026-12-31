<?php

namespace Paeire\LaravelDeployWatch\Tests;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Paeire\LaravelDeployWatch\Queue\QueueReader;

class RedisQueueTest extends TestCase
{
    use ReviewsQueues;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('queue.default', 'redis');
        $app['config']->set('queue.connections.redis', [
            'driver' => 'redis', 'connection' => 'default', 'queue' => 'default', 'retry_after' => 90, 'block_for' => null, 'after_commit' => false,
        ]);
        $app['config']->set('database.redis.options', ['prefix' => 'deploy-watch-tests:']);
        $app['config']->set('database.redis.default', ['host' => env('REDIS_HOST', '127.0.0.1'), 'port' => env('REDIS_PORT', 6379), 'database' => 9]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('REDIS_HOST')) {
            $this->markTestSkipped('Set REDIS_HOST to run the Redis tests.');
        }

        Redis::connection()->flushdb();
    }

    public function test_it_reads_every_state_without_moving_the_jobs(): void
    {
        foreach (range(1, 250) as $number) {
            Queue::push(new Jobs\V1\Same((string) $number));
        }

        Queue::pushOn('emails', new Jobs\V1\Same('a'));
        Queue::pop('emails');
        Queue::later(60, new Jobs\V1\Same('b'));
        Queue::connection('redis')->pushRaw($this->upgrade(Queue::connection('redis')->pop()->getRawBody()));
        $before = $this->contents();

        $report = $this->queueReport(['--queue' => ['default', 'emails']]);

        $this->assertTrue($report['passes']);
        $this->assertSame([250, 1, 1], [$report['queues'][0]['waiting'], $report['queues'][0]['delayed'], $report['queues'][0]['reserved']]);
        $this->assertSame([0, 0, 1], [$report['queues'][1]['waiting'], $report['queues'][1]['delayed'], $report['queues'][1]['reserved']]);
        $this->assertSame($before, $this->contents());
    }

    public function test_it_finds_a_job_that_the_new_code_breaks(): void
    {
        Queue::push(new Jobs\V1\Removed('a'));
        $body = Queue::connection('redis')->pop()->getRawBody();
        Redis::connection()->flushdb();
        Queue::connection('redis')->pushRaw($this->upgrade($body), 'reports');

        $report = $this->queueReport();

        $this->assertSame(['missing_class'], $this->codes($report));
        $this->assertSame(['redis:reports'], $report['findings'][0]['queues']);
    }

    public function test_it_finds_queues_of_this_application_that_nobody_reported(): void
    {
        config(['queue.default' => 'sync']);
        Queue::connection('redis')->pushRaw('{}', 'one:two');
        Redis::connection()->zadd('queues:later:delayed', 1, '{}');
        Redis::connection()->client()->setOption(\Redis::OPT_PREFIX, 'another-app:');
        Redis::connection()->rpush('queues:foreign', '{}');
        Redis::connection()->client()->setOption(\Redis::OPT_PREFIX, 'deploy-watch-tests:');

        $this->assertSame(['later', 'one:two'], array_column($this->queueReport()['queues'], 'queue'));
    }

    public function test_it_misses_no_reserved_job_while_others_finish(): void
    {
        $redis = Redis::connection();

        foreach (range(1, 1000) as $number) {
            $redis->zadd('queues:default:reserved', $number, "job-{$number}");
        }

        $seen = [];

        foreach ($this->app->make(QueueReader::class)->jobs('redis', 'default', 10000) as $payload) {
            $seen[$payload] = true;

            if (count($seen) === 50) {
                foreach (range(901, 1000) as $number) {
                    $redis->zrem('queues:default:reserved', "job-{$number}");
                }
            }
        }

        foreach (range(1, 900) as $number) {
            $this->assertArrayHasKey("job-{$number}", $seen);
        }
    }

    public function test_the_limit_keeps_the_jobs_that_run_first(): void
    {
        foreach (range(1, 450) as $number) {
            Redis::connection()->rpush('queues:default', "job-{$number}");
        }

        Redis::connection()->zadd('queues:default:delayed', 1, 'later');

        $seen = $this->read(251);

        $this->assertSame('later', $seen[0]);
        $this->assertEqualsCanonicalizing(array_map(fn (int $number) => "job-{$number}", range(1, 250)), array_slice($seen, 1));

        $report = $this->queueReport(['--limit' => 251]);
        $this->assertSame(251, $report['jobs']);
        $this->assertContains('queue_partly_checked', $this->codes($report));
        $this->assertContains('queue_partly_checked', $this->codes($this->queueReport(['--limit' => 1])));
        $this->assertNotContains('queue_partly_checked', $this->codes($this->queueReport(['--limit' => 451])));
    }

    public function test_it_misses_no_waiting_job_while_others_arrive(): void
    {
        foreach (range(1, 450) as $number) {
            Redis::connection()->rpush('queues:default', "job-{$number}");
        }

        $seen = $this->read(1000, function (int $count): void {
            if ($count === 50) {
                Redis::connection()->rpush('queues:default', ...array_map(fn (int $number) => "new-{$number}", range(1, 130)));
            }
        });

        $this->assertEqualsCanonicalizing(array_map(fn (int $number) => "job-{$number}", range(1, 450)), array_values(array_filter($seen, fn (string $job) => str_starts_with($job, 'job-'))));
    }

    public function test_the_limit_is_filled_when_the_old_jobs_finish_first(): void
    {
        foreach (range(1, 450) as $number) {
            Redis::connection()->rpush('queues:default', "job-{$number}");
        }

        $seen = $this->read(250, function (int $count): void {
            if ($count === 50) {
                Redis::connection()->ltrim('queues:default', 200, -1);
            }
        });

        $this->assertCount(250, $seen);
        $this->assertSame([], array_diff(array_map(fn (int $number) => "job-{$number}", range(201, 250)), $seen));
    }

    private function read(int $limit, ?callable $during = null): array
    {
        $seen = [];

        foreach ($this->app->make(QueueReader::class)->jobs('redis', 'default', $limit) as $payload) {
            $seen[] = $payload;
            $during === null || $during(count($seen));

            if (count($seen) === $limit) {
                break;
            }
        }

        return $seen;
    }

    public function test_an_unreachable_server_is_an_error(): void
    {
        config(['database.redis.default.port' => 1]);
        $this->app->forgetInstance('redis');
        $this->app->forgetInstance('queue');
        Queue::clearResolvedInstances();

        $this->artisan('deploy-watch:queue')->expectsOutputToContain('could not be checked')->assertExitCode(1);
    }

    private function contents(): array
    {
        $redis = Redis::connection();

        return [
            $redis->lrange('queues:default', 0, -1),
            $redis->zrange('queues:default:delayed', 0, -1),
            $redis->zrange('queues:default:reserved', 0, -1),
            $redis->zrange('queues:emails:reserved', 0, -1),
        ];
    }
}
