<?php

namespace Paeire\LaravelDeployWatch\Tests;

use Illuminate\Queue\Events\JobPopped;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Paeire\LaravelDeployWatch\Console\CheckCommand;
use Paeire\LaravelDeployWatch\Contracts\Clock;
use Paeire\LaravelDeployWatch\Identity;
use Paeire\LaravelDeployWatch\WorkerReporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

class HardeningTest extends TestCase
{
    #[DataProvider('lookalikeVersions')]
    public function test_versions_that_look_like_the_same_number_are_different(string $running, string $deployed): void
    {
        $this->release($running);
        $worker = $this->startWorker();
        $this->travel(30)->seconds();
        $this->deploy($deployed);
        $this->requestRestart();
        $this->loop($worker);

        $this->assertSame(['outdated'], $this->states($this->report()));
    }

    public static function lookalikeVersions(): array
    {
        return [['1.1', '1.10'], ['2', '2.0'], ['010', '10'], ['1e3', '1000'], ['0e1234', '0e9999']];
    }

    public function test_servers_that_look_like_the_same_number_are_different(): void
    {
        $this->onServer('10');
        $this->deploy('v2');
        $this->requestRestart();
        $this->onServer('1e1');
        $this->startWorker();

        $this->assertSame([], $this->report(['--server' => ['10']])['processes']);
        $this->assertSame(['unexpected_deployment'], $this->codes($this->report(['version' => 'v2', '--server' => ['1e1']])));
    }

    public function test_the_case_of_a_server_name_does_not_matter(): void
    {
        $this->onServer('Web-9');
        $this->deploy('v1');
        $this->requestRestart();
        $this->startWorker();

        $this->assertTrue($this->report(['version' => 'v1', '--server' => ['WEB-9']])['passes']);
    }

    public function test_a_numeric_queue_name_can_be_expected(): void
    {
        $this->deploy('v1');
        $this->requestRestart();
        $this->startWorker('10');

        $this->assertTrue($this->report(['--expect' => ['10:1']])['passes']);
    }

    public function test_the_check_fails_when_the_deployment_was_not_recorded(): void
    {
        $worker = $this->runningVersion('v1');
        $this->requestRestart();
        $this->finish();
        $this->loop($worker);

        $this->assertTrue($this->report()['passes']);
        $this->assertTrue($this->report(['version' => 'v1'])['passes']);

        $report = $this->report(['version' => 'v2']);

        $this->assertFalse($report['passes']);
        $this->assertSame(['unexpected_deployment'], $this->codes($report));
    }

    public function test_the_check_fails_when_the_expected_deployment_has_not_restarted_the_workers(): void
    {
        $worker = $this->runningVersion('v1');
        $this->deploy('v2');
        $this->loop($worker);

        $this->assertTrue($this->report()['passes']);
        $this->assertFalse($this->report(['version' => 'v2'])['passes']);
    }

    public function test_another_server_in_progress_does_not_fail_the_expected_version(): void
    {
        $this->onServer('web-2');
        $this->deploy('v2');
        $this->onServer('web-1');
        $this->deploy('v2');
        $this->requestRestart();
        $this->travel(1)->seconds();
        $this->startWorker();
        $this->finish();

        $report = $this->report(['version' => 'v2']);

        $this->assertTrue($report['passes']);
        $this->assertSame(['restart_not_requested'], $this->codes($report));
    }

    public function test_the_check_does_not_write(): void
    {
        $this->deploy('v1');
        $this->startWorker();
        $this->report();

        $this->assertNull(DB::table('deploy_watch_deployment_servers')->value('restart_requested_at'));
    }

    public function test_a_failed_deployment_is_reported_and_its_version_is_not_accepted(): void
    {
        $old = $this->runningVersion('v1');
        $this->deploy('v2');
        $this->startWorker();
        $this->finish(['--step' => 'migrate']);
        $this->loop($old);

        $report = $this->report();

        $this->assertFalse($report['passes']);
        $this->assertSame(['v1' => 'current', 'v2' => 'outdated'], array_column($report['processes'], 'state', 'version'));
        $this->assertContains('failed_deployment', $this->codes($report));
    }

    public function test_nothing_is_written_while_the_time_limit_of_a_job_is_running(): void
    {
        $this->startWorker();
        $this->travel(5)->minutes();
        DB::enableQueryLog();
        $job = new SyncJob($this->app, '{}', 'redis', 'default');

        event(new JobProcessing('redis', $job));
        $this->assertSame([], DB::getQueryLog());

        event(new JobPopped('redis', $job));
        $this->assertCount(1, DB::getQueryLog());
    }

    public function test_a_worker_waits_longer_after_each_failure(): void
    {
        DB::commit();
        Schema::drop('deploy_watch_processes');
        event(new WorkerStarting('redis', 'default', new WorkerOptions));
        $worker = $this->app->make(WorkerReporter::class);
        $attempts = [];

        foreach (range(1, 400) as $second) {
            $this->travel(1)->seconds();
            FakeClock::$calls = 0;
            $this->work($worker);
            $this->loop($worker);

            if (FakeClock::$calls > 0) {
                $attempts[] = $second;
            }
        }

        $this->assertSame([30, 90, 210], $attempts);
    }

    public function test_a_slow_write_makes_the_worker_wait_longer(): void
    {
        $this->app->bind(Clock::class, SlowClock::class);
        $this->onServer('web-1');
        $worker = $this->startWorker();
        DB::enableQueryLog();
        $this->work($worker);
        $this->travel(20)->seconds();
        $this->loop($worker);

        $this->assertSame([], DB::getQueryLog());
    }

    public function test_a_worker_in_trouble_does_not_write_when_it_stops(): void
    {
        $worker = $this->startWorker();
        $this->breakStorageDuring(function () use ($worker) {
            $this->travel(20)->seconds();
            $this->loop($worker);
        });
        event(new WorkerStopping);

        $this->assertSame(1, DB::table('deploy_watch_processes')->count());
    }

    #[RequiresPhpExtension('pcntl')]
    public function test_a_worker_killed_during_a_job_is_silent_once_the_job_had_to_end(): void
    {
        $this->deploy('v1');
        $this->requestRestart();
        $this->work($this->startWorker(), timeout: 120);

        $this->travel(170)->seconds();
        $this->assertSame(['current'], $this->states($this->report()));

        $this->travel(20)->seconds();
        $this->assertSame(['silent'], $this->states($this->report()));
    }

    public function test_a_longer_job_extends_the_tolerance(): void
    {
        $this->deploy('v1');
        $this->requestRestart();
        $worker = $this->startWorker();
        $this->work($worker);
        $this->work($worker, timeout: 600);
        $this->travel(5)->minutes();

        $this->assertSame(['current'], $this->states($this->report()));
    }

    public function test_a_job_without_a_time_limit_uses_the_default_tolerance(): void
    {
        $this->deploy('v1');
        $this->requestRestart();
        $this->work($this->startWorker(), timeout: 0);
        $this->travel(59)->minutes();
        $this->assertSame(['current'], $this->states($this->report()));

        $this->travel(2)->minutes();
        $this->assertSame(['silent'], $this->states($this->report()));
    }

    public function test_a_worker_with_many_queues_is_visible(): void
    {
        $queues = implode(',', array_map(fn (int $number) => "queue-number-{$number}", range(1, 60)));
        $this->release('v1');
        $worker = $this->startWorker($queues);
        $this->travel(30)->seconds();
        $this->deploy('v2');
        $this->requestRestart();
        $this->loop($worker);

        $report = $this->report(['--expect' => ["{$queues}:1"]]);

        $this->assertSame([$queues], array_column($report['processes'], 'name'));
        $this->assertSame(['outdated'], $this->states($report));
    }

    public function test_values_that_do_not_fit_are_shortened_the_same_way_everywhere(): void
    {
        $version = str_repeat('é', 400);
        config(['deploy-watch.app' => str_repeat('a', 400)]);
        $this->onServer(str_repeat('s', 400));
        $this->deploy($version);
        $this->requestRestart();
        $this->startWorker();
        $this->finish(['--step' => str_repeat('x', 400), '--failed' => true]);

        $this->assertSame(['current'], $this->states($this->report()));
        $this->assertFalse($this->report(['version' => str_repeat('é', 401)])['passes']);
        $this->assertNotContains('unexpected_deployment', $this->codes($this->report(['version' => $version])));
    }

    public function test_printed_values_cannot_change_the_output(): void
    {
        $this->deploy("<fg=green>v9</>\e]0;x\x07\nsecond");
        $this->assertStringContainsString('[<fg=green>v9</>]0;x]', Artisan::output() ?: $this->startOutput());
        $this->requestRestart();
        $this->travel(1)->seconds();
        $this->release('<options=bold>v1</>');
        $this->startWorker('<fg=red>mail</>');
        Artisan::call('deploy-watch:check');
        $output = Artisan::output();

        $this->assertStringContainsString('| <fg=red>mail</> | <options=bold>v1</> | <fg=green>v9</>]0;x |', $output);
        $this->assertStringContainsString('[<fg=red>mail</>]', $output);
        $this->assertStringNotContainsString("\e", $output);
        $this->assertStringNotContainsString("\x07", $output);
        $this->assertStringNotContainsString('second', $output);
        $this->assertStringNotContainsString('\\<', $output);
    }

    public function test_the_json_output_keeps_the_values_as_they_are(): void
    {
        $this->deploy('<info>v1</info>');
        $this->requestRestart();
        $this->startWorker();

        $this->assertSame(['<info>v1</info>'], array_column($this->report()['processes'], 'version'));
    }

    public function test_invalid_utf8_does_not_break_the_report(): void
    {
        $this->deploy('v1');
        $this->requestRestart();
        $this->release("v1\xff");
        $this->startWorker();

        $this->assertSame(['v1?'], array_column($this->report()['processes'], 'version'));
    }

    #[DataProvider('invalidAddresses')]
    public function test_an_invalid_address_is_rejected(string $url): void
    {
        $this->artisan('deploy-watch:start', ['version' => 'v1', '--url' => $url])->assertExitCode(2);
        $this->assertSame(0, DB::table('deploy_watch_deployments')->count());
    }

    public static function invalidAddresses(): array
    {
        return [['javascript:alert(1)'], ['javascript://example.com/%0aalert(1)'], ['not an address'], ['https://example.com/'.str_repeat('x', 2000)]];
    }

    public function test_a_valid_address_is_stored(): void
    {
        $this->deploy('v1', ['--url' => 'https://example.com/runs/1']);

        $this->assertSame(['url' => 'https://example.com/runs/1'], json_decode(DB::table('deploy_watch_deployments')->value('meta'), true));
    }

    public function test_failures_do_not_print_the_query(): void
    {
        $this->breakStorageDuring(function () {
            Artisan::call('deploy-watch:start', ['version' => 'secret-version']);
            $short = Artisan::output();
            Artisan::call('deploy-watch:start', ['version' => 'secret-version', '-v' => true]);
            $long = Artisan::output();
            Artisan::call('deploy-watch:check', ['--json' => true]);
            $report = json_decode(Artisan::output(), true);

            $this->assertStringContainsString('QueryException', $short);
            $this->assertStringNotContainsString('select', $short);
            $this->assertStringContainsString('SQLSTATE', $long);
            $this->assertFalse($report['passes']);
            $this->assertStringNotContainsString('select', $report['error']);
        });
    }

    #[DataProvider('invalidWaits')]
    public function test_an_invalid_wait_is_rejected(string $wait): void
    {
        $this->artisan(CheckCommand::class, ['--wait' => $wait])->assertExitCode(2);
    }

    public static function invalidWaits(): array
    {
        return [['abc'], ['-5'], ['1.5'], ['']];
    }

    public function test_meaningless_times_fall_back_to_a_safe_minimum(): void
    {
        config([
            'deploy-watch.forget_processes_after_seconds' => 0,
            'deploy-watch.heartbeat_seconds' => 0,
            'deploy-watch.silent_after_seconds' => 0,
        ]);
        $this->deploy('v1');
        $this->requestRestart();
        $worker = $this->startWorker();
        $this->travel(2)->seconds();
        $this->startWorker();

        $this->assertSame(2, DB::table('deploy_watch_processes')->count());
        DB::enableQueryLog();
        $this->loop($this->app->make(WorkerReporter::class));
        $this->assertSame([], DB::getQueryLog());
        $this->assertSame(['current', 'current'], $this->states($this->report()));
    }

    public function test_applications_with_similar_names_never_share_a_deployment(): void
    {
        $this->deploy('v1');
        $this->app->detectEnvironment(fn () => 'staging');
        $this->onServer('web-1');
        $this->deploy('v1');

        $this->assertSame(2, DB::table('deploy_watch_deployments')->count());
        $this->assertSame('staging', $this->app->make(Identity::class)->environment);
    }

    public function test_a_server_keeps_its_own_history_when_others_deploy_a_lot(): void
    {
        $this->deploy('v1');
        $this->requestRestart();
        $this->finish();
        $worker = $this->startWorker();
        $this->travel(1)->minutes();
        $this->otherDeployments(510);
        $this->loop($worker);

        $report = $this->report(['version' => 'v1', '--server' => ['web-1']]);

        $this->assertSame(['current'], $this->states($report));
        $this->assertTrue($report['passes']);
    }

    public function test_old_deployments_are_pruned_except_the_ones_in_use(): void
    {
        $this->deploy('v1');
        $this->requestRestart();
        $this->finish();
        $this->travel(1)->days();
        $this->deploy('v2');
        $this->requestRestart();
        $this->finish();
        $this->travel(1)->days();
        $this->deploy('v3', ['--no-restart' => true]);
        $this->finish();
        $this->travel(400)->days();

        $this->artisan('deploy-watch:prune')->assertSuccessful();

        $this->assertSame(['v2', 'v3'], DB::table('deploy_watch_deployments')->orderBy('version')->pluck('version')->all());
        $this->assertSame(2, DB::table('deploy_watch_deployment_servers')->count());
        $this->artisan('deploy-watch:prune', ['--days' => '0'])->assertExitCode(2);
    }

    private function runningVersion(string $version): WorkerReporter
    {
        $this->deploy($version);
        $this->requestRestart();
        $this->travel(1)->seconds();
        $worker = $this->startWorker();
        $this->finish();
        $this->travel(30)->seconds();

        return $worker;
    }

    private function startOutput(): string
    {
        Artisan::call('deploy-watch:start', ['version' => "<fg=green>v9</>\e]0;x\x07\nsecond"]);

        return Artisan::output();
    }

    private function breakStorageDuring(callable $callback): void
    {
        DB::commit();
        Schema::rename('deploy_watch_processes', 'hidden_processes');
        Schema::rename('deploy_watch_deployments', 'hidden_deployments');

        try {
            $callback();
        } finally {
            Schema::rename('hidden_processes', 'deploy_watch_processes');
            Schema::rename('hidden_deployments', 'deploy_watch_deployments');
        }
    }

    private function otherDeployments(int $count): void
    {
        $now = now()->getTimestamp();
        $ids = array_map(fn () => (string) Str::uuid7(), range(1, $count));

        foreach (array_chunk($ids, 100) as $chunk) {
            DB::table('deploy_watch_deployments')->insert(array_map(fn (string $id) => [
                'id' => $id, 'app' => 'shop', 'environment' => 'testing', 'version' => 'other', 'status' => 'succeeded', 'started_at' => $now,
            ], $chunk));
            DB::table('deploy_watch_deployment_servers')->insert(array_map(fn (string $id) => [
                'deployment_id' => $id, 'server' => 'web-2', 'status' => 'succeeded', 'started_at' => $now, 'restart_requested_at' => $now,
            ], $chunk));
        }
    }
}
