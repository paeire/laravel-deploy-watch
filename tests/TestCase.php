<?php

namespace Paeire\LaravelDeployWatch\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobPopped;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase as Orchestra;
use Paeire\LaravelDeployWatch\Contracts\Clock;
use Paeire\LaravelDeployWatch\DeployWatchServiceProvider;
use Paeire\LaravelDeployWatch\Identity;
use Paeire\LaravelDeployWatch\Store;
use Paeire\LaravelDeployWatch\WorkerReporter;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected string $revision;

    protected function getPackageProviders($app): array
    {
        return [DeployWatchServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        FakeClock::$skew = 0;
        Carbon::setTestNow('2026-12-28 12:00:00');
        $this->revision = tempnam(sys_get_temp_dir(), 'revision');

        $app->bind(Clock::class, FakeClock::class);
        $app['config']->set('database.default', env('DB_CONNECTION', 'testing'));
        $app['config']->set('cache.default', 'array');
        $app['config']->set('deploy-watch.app', 'shop');
        $app['config']->set('deploy-watch.server', 'web-1');
        $app['config']->set('deploy-watch.version_file', $this->revision);
    }

    protected function tearDown(): void
    {
        @unlink($this->revision);

        parent::tearDown();
    }

    protected function release(string $version): void
    {
        file_put_contents($this->revision, $version."\n");
    }

    protected function onServer(string $server): void
    {
        config(['deploy-watch.server' => $server]);

        foreach ([Identity::class, Store::class, WorkerReporter::class] as $class) {
            $this->app->forgetInstance($class);
        }
    }

    protected function startWorker(string $queue = 'default'): WorkerReporter
    {
        $this->app->forgetInstance(WorkerReporter::class);
        event(new WorkerStarting('redis', $queue, new WorkerOptions));
        $reporter = $this->app->make(WorkerReporter::class);
        DB::table('deploy_watch_processes')->where('facts->pid', getmypid())
            ->update(['facts' => json_encode(['pid' => random_int(100000, 999999)])]);

        return $reporter;
    }

    protected function loop(WorkerReporter $reporter): void
    {
        $reporter->looping(new Looping('redis', 'default', new WorkerOptions));
    }

    protected function work(WorkerReporter $reporter, ?int $timeout = null): void
    {
        $reporter->popped(new JobPopped('redis', new SyncJob($this->app, json_encode(['timeout' => $timeout]), 'redis', 'default')));
    }

    protected function deploy(string $version, array $options = []): void
    {
        $this->artisan('deploy-watch:start', ['version' => $version, ...$options])->assertSuccessful();
        $this->release($version);
    }

    protected function finish(array $options = []): void
    {
        $this->artisan('deploy-watch:finish', $options)->assertSuccessful();
    }

    protected function requestRestart(bool $signal = true): void
    {
        if ($signal) {
            cache()->forever('illuminate:queue:restart', Carbon::now()->getTimestamp());
        }

        $this->app->make(Store::class)->requestRestart($this->app->make(Identity::class)->server);
    }

    protected function report(array $options = []): array
    {
        $code = Artisan::call('deploy-watch:check', ['--json' => true, ...$options]);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame($report['passes'] ? 0 : 1, $code);

        return $report;
    }

    protected function states(array $report): array
    {
        return array_column($report['processes'], 'state');
    }

    protected function codes(array $report): array
    {
        return array_column($report['findings'], 'code');
    }
}
