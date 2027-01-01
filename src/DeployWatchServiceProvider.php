<?php

namespace Paeire\LaravelDeployWatch;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\JobPopped;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\ServiceProvider;
use Paeire\LaravelDeployWatch\Console\CheckCommand;
use Paeire\LaravelDeployWatch\Console\FinishCommand;
use Paeire\LaravelDeployWatch\Console\PruneCommand;
use Paeire\LaravelDeployWatch\Console\QueueCommand;
use Paeire\LaravelDeployWatch\Console\StartCommand;
use Paeire\LaravelDeployWatch\Contracts\Clock;
use Paeire\LaravelDeployWatch\Contracts\ResolvesVersion;
use Paeire\LaravelDeployWatch\Support\DatabaseClock;
use Paeire\LaravelDeployWatch\Support\RestartSignal;
use Paeire\LaravelDeployWatch\Support\Text;
use Paeire\LaravelDeployWatch\Support\WriteLimit;
use Throwable;

class DeployWatchServiceProvider extends ServiceProvider
{
    private const RESTART_COMMANDS = ['queue:restart', 'horizon:terminate'];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/deploy-watch.php', 'deploy-watch');

        $this->app->singleton(Identity::class, fn (Application $app) => new Identity(
            Text::line(config('deploy-watch.app'), Text::APP) ?? 'laravel',
            Text::line((string) $app->environment(), Text::ENVIRONMENT) ?? 'production',
            Text::server(config('deploy-watch.server')) ?? Text::server(gethostname() ?: null) ?? 'unknown',
        ));

        $this->app->bind(ResolvesVersion::class, function (Application $app) {
            $resolver = config('deploy-watch.version_resolver');

            return $resolver !== null ? $app->make($resolver) : new VersionResolver(
                config('deploy-watch.version'),
                config('deploy-watch.version_file'),
                $app->basePath(),
            );
        });

        $this->app->bindIf(Clock::class, fn (Application $app) => new DatabaseClock(
            $app->make('db')->connection(config('deploy-watch.connection')),
        ));

        $this->app->singleton(Store::class, fn (Application $app) => new Store(
            $app->make('db')->connection(config('deploy-watch.connection')),
            $app->make(Identity::class),
            $app->make(Clock::class),
            $this->seconds('join_window_seconds', 0),
            $this->seconds('deployment_timeout_seconds', 60),
        ));

        $this->app->singleton(WorkerReporter::class, fn (Application $app) => new WorkerReporter(
            $app->make(Store::class),
            $app->make(ResolvesVersion::class),
            $app->make(RestartSignal::class),
            $app->make(Identity::class),
            $app->version(),
            new WriteLimit(
                $app->make('db')->connection(config('deploy-watch.connection')),
                $this->seconds('write_timeout_seconds', 0),
            ),
            $this->seconds('heartbeat_seconds', 1),
            $this->silentAfter(),
            $this->seconds('forget_processes_after_seconds', 3600),
        ));

        $this->app->bind(Inspector::class, fn (Application $app) => new Inspector(
            $app->make(Store::class),
            $app->make(RestartSignal::class),
            array_map(fn (string $check) => $app->make($check), config('deploy-watch.checks')),
            $this->silentAfter(),
            $this->seconds('grace_seconds', 0),
            config('deploy-watch.busy_tolerance_seconds'),
            $this->seconds('deployment_timeout_seconds', 60),
        ));
    }

    public function boot(Dispatcher $events): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->publishes([__DIR__.'/../config/deploy-watch.php' => config_path('deploy-watch.php')], 'deploy-watch-config');
        $this->commands([StartCommand::class, FinishCommand::class, CheckCommand::class, PruneCommand::class, QueueCommand::class]);

        if (! config('deploy-watch.enabled')) {
            return;
        }

        $events->listen(WorkerStarting::class, function (WorkerStarting $event): void {
            $this->reporting(fn (WorkerReporter $reporter) => $reporter->starting($event));
        });
        $events->listen(Looping::class, function (Looping $event): void {
            $this->reporting(fn (WorkerReporter $reporter) => $reporter->looping($event));
        });
        $events->listen(JobPopped::class, function (JobPopped $event): void {
            $this->reporting(fn (WorkerReporter $reporter) => $reporter->popped($event));
        });
        $events->listen(JobTimedOut::class, function (): void {
            $this->reporting(fn (WorkerReporter $reporter) => $reporter->timedOut());
        });
        $events->listen(WorkerStopping::class, function (): void {
            $this->reporting(fn (WorkerReporter $reporter) => $reporter->stopping());
        });
        $events->listen(CommandFinished::class, function (CommandFinished $event): void {
            if ($event->exitCode === 0 && in_array($event->command, self::RESTART_COMMANDS, true)) {
                $this->restartRequested();
            }
        });
    }

    private function silentAfter(): int
    {
        return $this->seconds('silent_after_seconds', 2 * $this->seconds('heartbeat_seconds', 1));
    }

    private function seconds(string $key, int $minimum): int
    {
        return max($minimum, (int) config('deploy-watch.'.$key));
    }

    private function reporting(callable $callback): void
    {
        try {
            $callback($this->app->make(WorkerReporter::class));
        } catch (Throwable) {
            return;
        }
    }

    private function restartRequested(): void
    {
        try {
            $this->app->make(Store::class)->requestRestart($this->app->make(Identity::class)->server);
        } catch (Throwable) {
            return;
        }
    }
}
