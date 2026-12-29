<?php

namespace Paeire\LaravelDeployWatch\Tests;

use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Paeire\LaravelDeployWatch\WorkerReporter;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

class WorkerVersionTest extends TestCase
{
    public function test_a_worker_on_the_deployed_version_passes(): void
    {
        $this->deploy('v1');
        $this->requestRestart();
        $this->travel(1)->seconds();
        $this->startWorker();

        $report = $this->report();

        $this->assertTrue($report['passes']);
        $this->assertSame(['current'], $this->states($report));
        $this->assertSame([], $report['findings']);
    }

    public function test_a_worker_keeps_the_version_it_started_with(): void
    {
        $this->release('v1');
        $worker = $this->startWorker();
        $this->release('v2');
        $this->travel(30)->seconds();
        $this->loop($worker);

        $this->assertSame('v1', DB::table('deploy_watch_processes')->value('version'));
    }

    public function test_a_worker_that_missed_the_restart_is_outdated(): void
    {
        $this->release('v1');
        $worker = $this->startWorker();
        $this->travel(30)->seconds();
        $this->deploy('v2');
        $this->requestRestart();
        $this->travel(20)->seconds();
        $this->loop($worker);

        $report = $this->report();

        $this->assertFalse($report['passes']);
        $this->assertSame(['outdated'], $this->states($report));
        $this->assertStringContainsString('It has not restarted', $report['processes'][0]['reason']);
    }

    public function test_it_explains_that_a_worker_uses_another_cache(): void
    {
        $this->release('v1');
        $this->startWorker();
        $this->travel(10)->seconds();
        $this->deploy('v2');
        $this->requestRestart();

        $this->assertStringContainsString('same cache store and prefix', $this->report()['processes'][0]['reason']);
    }

    public function test_it_explains_that_no_restart_signal_was_sent(): void
    {
        $this->release('v1');
        $this->startWorker();
        $this->travel(10)->seconds();
        $this->deploy('v2');
        $this->finish();

        $this->assertStringContainsString('No restart signal', $this->report()['processes'][0]['reason']);
    }

    public function test_a_worker_started_from_an_old_image_fails(): void
    {
        $this->deploy('v2');
        $this->requestRestart();
        $this->travel(5)->seconds();
        $this->release('v1');
        $this->startWorker();

        $report = $this->report();

        $this->assertFalse($report['passes']);
        $this->assertSame(['old_image'], $this->states($report));
    }

    public function test_a_worker_that_booted_with_the_latest_signal_is_an_old_image(): void
    {
        $this->deploy('v2');
        cache()->forever('illuminate:queue:restart', now()->getTimestamp());
        $this->release('v1');
        event(new WorkerStarting('redis', 'default', new WorkerOptions));
        $this->travel(1)->seconds();
        $this->requestRestart(signal: false);

        $this->assertSame(['old_image'], $this->states($this->report()));
    }

    public function test_an_old_signal_does_not_count_as_a_restart(): void
    {
        cache()->forever('illuminate:queue:restart', now()->getTimestamp());
        $this->release('v1');
        event(new WorkerStarting('redis', 'default', new WorkerOptions));
        $this->travel(10)->seconds();
        $this->deploy('v2');
        $this->finish();

        $report = $this->report();

        $this->assertSame(['outdated'], $this->states($report));
        $this->assertStringContainsString('No restart signal', $report['processes'][0]['reason']);
    }

    public function test_a_busy_worker_is_finishing_until_the_grace_period_ends(): void
    {
        $this->release('v1');
        $worker = $this->startWorker();
        $this->work($worker, timeout: 7200);
        $this->travel(10)->minutes();
        $this->deploy('v2');
        $this->requestRestart();

        $report = $this->report();
        $this->assertTrue($report['passes']);
        $this->assertSame(['finishing'], $this->states($report));
        $this->assertFalse($this->report(['--strict' => true])['passes']);

        $this->travel(301)->seconds();

        $report = $this->report();
        $this->assertFalse($report['passes']);
        $this->assertSame(['outdated'], $this->states($report));
    }

    #[RequiresPhpExtension('pcntl')]
    public function test_the_tolerance_for_long_jobs_depends_on_the_queue(): void
    {
        config(['deploy-watch.busy_tolerance_seconds.queues' => ['reports' => 7200]]);
        $this->deploy('v1');
        $this->requestRestart();
        $this->work($this->startWorker());
        $this->work($this->startWorker('high,reports'));
        $this->travel(30)->minutes();

        $states = array_column($this->report()['processes'], 'state', 'name');

        $this->assertSame(['default' => 'silent', 'high,reports' => 'current'], $states);
    }

    public function test_a_silent_worker_fails(): void
    {
        $this->deploy('v1');
        $this->requestRestart();
        $this->startWorker();
        $this->travel(2)->minutes();

        $report = $this->report();

        $this->assertFalse($report['passes']);
        $this->assertSame(['silent'], $this->states($report));
        $this->assertSame(['missing_workers', 'silent'], $this->codes($report));
    }

    public function test_a_worker_that_died_before_the_deployment_is_ignored(): void
    {
        $this->release('v1');
        $this->startWorker('old');
        $this->travel(10)->minutes();
        $this->deploy('v2');
        $this->requestRestart();
        $this->startWorker();

        $report = $this->report();

        $this->assertTrue($report['passes']);
        $this->assertCount(1, $report['processes']);
    }

    public function test_a_killed_worker_is_ignored_once_it_has_been_replaced(): void
    {
        $this->deploy('v1');
        $this->requestRestart();
        $this->startWorker();
        $this->travel(5)->seconds();
        $worker = $this->startWorker();
        $this->travel(65)->seconds();
        $this->loop($worker);

        $report = $this->report();

        $this->assertTrue($report['passes']);
        $this->assertCount(1, $report['processes']);
    }

    public function test_a_process_that_reuses_the_same_pid_replaces_the_previous_one(): void
    {
        $this->app->forgetInstance(WorkerReporter::class);
        $this->release('v1');
        event(new WorkerStarting('redis', 'default', new WorkerOptions));
        $this->app->forgetInstance(WorkerReporter::class);
        event(new WorkerStarting('redis', 'default', new WorkerOptions));

        $this->assertSame(1, DB::table('deploy_watch_processes')->count());
    }

    public function test_two_workers_on_the_same_queue_are_tracked_separately(): void
    {
        $this->deploy('v1');
        $this->requestRestart();
        $this->startWorker();
        $this->startWorker();

        $this->assertTrue($this->report(['--expect' => ['2']])['passes']);
        $this->assertTrue($this->report(['--expect' => ['default:2']])['passes']);
        $this->assertFalse($this->report(['--expect' => ['3']])['passes']);
        $this->assertFalse($this->report(['--expect' => ['default:2', 'emails:1']])['passes']);
    }

    public function test_no_workers_is_a_failure_unless_none_are_expected(): void
    {
        $this->deploy('v1');
        $this->finish();

        $this->assertSame(['missing_workers'], $this->codes($this->report()));
        $this->assertTrue($this->report(['--expect' => ['0']])['passes']);
    }

    public function test_an_invalid_expectation_is_rejected(): void
    {
        $this->artisan('deploy-watch:check', ['--expect' => ['many']])->assertExitCode(2);
    }

    public function test_a_worker_without_a_reference_is_unknown(): void
    {
        $this->release('v1');
        $this->startWorker();

        $report = $this->report();

        $this->assertFalse($report['passes']);
        $this->assertSame(['unknown'], $this->states($report));
    }

    public function test_a_worker_without_a_version_is_unknown(): void
    {
        $this->artisan('deploy-watch:start', ['version' => 'v1'])->assertSuccessful();
        $this->requestRestart();
        config(['deploy-watch.version_file' => '/missing']);
        $this->startWorker();

        $this->assertSame(['unknown'], $this->states($this->report()));
    }

    public function test_a_worker_that_stops_cleanly_is_forgotten(): void
    {
        $this->release('v1');
        $this->startWorker();
        event(new WorkerStopping);

        $this->assertSame(0, DB::table('deploy_watch_processes')->count());
    }

    public function test_short_jobs_do_not_write_on_every_iteration(): void
    {
        $this->release('v1');
        $worker = $this->startWorker();
        DB::enableQueryLog();

        foreach (range(1, 50) as $ignored) {
            $this->work($worker);
            $this->loop($worker);
        }

        $this->assertLessThanOrEqual(1, count(DB::getQueryLog()));
    }

    public function test_the_time_comes_from_the_database(): void
    {
        FakeClock::$skew = 7200;
        $this->release('v1');
        $this->startWorker();

        $expected = now()->getTimestamp() + 7200;
        $row = DB::table('deploy_watch_processes')->first();

        $this->assertSame([$expected, $expected], [(int) $row->started_at, (int) $row->seen_at]);
    }

    public function test_a_storage_failure_never_stops_the_worker(): void
    {
        DB::commit();
        Schema::drop('deploy_watch_processes');

        $worker = $this->startWorkerWithoutStorage();
        $this->work($worker);
        $this->travel(30)->seconds();
        $this->loop($worker);
        event(new WorkerStopping);

        $this->assertFalse(Schema::hasTable('deploy_watch_processes'));
    }

    public function test_a_worker_registers_once_the_storage_is_available(): void
    {
        DB::commit();
        Schema::rename('deploy_watch_processes', 'hidden');
        $this->release('v1');
        $worker = $this->startWorkerWithoutStorage();
        $startedAt = now()->getTimestamp();
        Schema::rename('hidden', 'deploy_watch_processes');
        $this->release('v2');
        $this->travel(30)->seconds();
        $this->loop($worker);

        $row = DB::table('deploy_watch_processes')->first();

        $this->assertSame(['v1', $startedAt], [$row->version, (int) $row->started_at]);
    }

    private function startWorkerWithoutStorage(): WorkerReporter
    {
        event(new WorkerStarting('redis', 'default', new WorkerOptions));

        return $this->app->make(WorkerReporter::class);
    }
}
