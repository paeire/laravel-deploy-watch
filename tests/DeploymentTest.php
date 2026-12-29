<?php

namespace Paeire\LaravelDeployWatch\Tests;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

class DeploymentTest extends TestCase
{
    public function test_two_servers_share_a_deployment_while_it_is_running(): void
    {
        $this->deploy('v1');
        $this->onServer('web-2');
        $this->deploy('v1');

        $this->assertSame(1, DB::table('deploy_watch_deployments')->count());
        $this->assertSame(2, DB::table('deploy_watch_deployment_servers')->count());

        $this->finish();
        $this->assertSame('running', $this->deploymentStatus('v1'));

        $this->onServer('web-1');
        $this->finish();
        $this->assertSame('succeeded', $this->deploymentStatus('v1'));
    }

    public function test_a_second_server_joins_a_deployment_that_just_finished(): void
    {
        $this->deploy('v1');
        $this->finish();
        $this->travel(5)->minutes();
        $this->onServer('web-2');
        $this->deploy('v1');

        $this->assertSame(1, DB::table('deploy_watch_deployments')->count());
        $this->assertSame('running', $this->deploymentStatus('v1'));
    }

    public function test_a_later_server_starts_a_new_deployment(): void
    {
        $this->deploy('v1');
        $this->finish();
        $this->travel(16)->minutes();
        $this->onServer('web-2');
        $this->deploy('v1');

        $this->assertSame(2, DB::table('deploy_watch_deployments')->count());
    }

    public function test_deploying_the_same_version_again_is_a_new_deployment(): void
    {
        $this->deploy('v1');
        $this->finish();
        $this->deploy('v1');

        $this->assertSame(2, DB::table('deploy_watch_deployments')->count());
    }

    public function test_repeating_the_start_reuses_the_running_deployment(): void
    {
        $this->deploy('v1');
        $this->deploy('v1');

        $this->assertSame(1, DB::table('deploy_watch_deployment_servers')->count());
    }

    public function test_a_failed_server_fails_the_deployment(): void
    {
        $this->deploy('v1');
        $this->artisan('deploy-watch:finish', ['--step' => 'migrate'])->assertSuccessful();

        $this->assertSame('failed', $this->deploymentStatus('v1'));
        $this->assertSame('migrate', DB::table('deploy_watch_deployment_servers')->value('failed_step'));
    }

    public function test_servers_are_compared_with_their_own_deployment(): void
    {
        $this->deploy('v1');
        $this->requestRestart();
        $this->startWorker();
        $this->finish();
        $this->onServer('web-2');
        $this->deploy('v1');
        $this->requestRestart();
        $worker = $this->startWorker();
        $this->finish();
        $this->travel(30)->seconds();
        $this->deploy('v2');
        $this->requestRestart();
        $this->travel(1)->seconds();
        $worker->stopping();
        $this->startWorker();

        $report = $this->report();

        $this->assertTrue($report['passes']);
        $this->assertSame(['v1', 'v2'], array_column($report['processes'], 'version'));
    }

    public function test_a_worker_on_an_unlisted_server_is_compared_with_the_latest_deployment(): void
    {
        $this->deploy('v1');
        $this->requestRestart();
        $this->onServer('f3a9c1');
        $this->startWorker();

        $this->assertTrue($this->report()['passes']);
    }

    public function test_a_change_that_does_not_affect_workers_keeps_them_current(): void
    {
        $this->deploy('v1');
        $this->requestRestart();
        $worker = $this->startWorker();
        $this->finish();
        $this->travel(30)->seconds();
        $this->deploy('v2', ['--no-restart' => true]);
        $this->finish();
        $this->loop($worker);
        $this->startWorker();

        $report = $this->report();

        $this->assertTrue($report['passes']);
        $this->assertSame(['v1', 'v2'], array_column($report['processes'], 'version'));
    }

    public function test_a_rollback_is_linked_to_the_deployment_it_undoes(): void
    {
        $this->deploy('v1');
        $this->finish();
        $this->travel(1)->minutes();
        $this->deploy('v2');
        $this->requestRestart();
        $worker = $this->startWorker();
        $this->finish();
        $this->travel(1)->minutes();
        $this->deploy('v1', ['--rollback' => true]);
        $this->requestRestart();
        $this->loop($worker);

        $this->assertSame(['outdated'], $this->states($this->report()));

        $worker->stopping();
        $this->startWorker();
        $this->finish();

        $this->assertTrue($this->report()['passes']);
        $this->assertSame('rolled_back', $this->deploymentStatus('v2'));
    }

    public function test_workers_keep_the_previous_reference_until_the_restart_is_requested(): void
    {
        $this->deploy('v1');
        $this->requestRestart();
        $this->startWorker();
        $this->finish();
        $this->travel(10)->seconds();
        $this->deploy('v2');
        $this->onServer('web-2');

        $report = $this->report();

        $this->assertSame(['current'], $this->states($report));
        $this->assertSame(['restart_not_requested'], $this->codes($report));
    }

    public function test_finishing_without_a_restart_still_detects_old_workers(): void
    {
        $this->release('v1');
        $this->startWorker();
        $this->travel(10)->seconds();
        $this->deploy('v2');
        $this->finish();

        $this->assertSame(['outdated'], $this->states($this->report()));
    }

    public function test_the_restart_command_is_noticed(): void
    {
        $this->deploy('v1');
        event(new CommandFinished('queue:restart', new ArrayInput([]), new NullOutput, 1));
        $this->assertNull(DB::table('deploy_watch_deployment_servers')->value('restart_requested_at'));

        event(new CommandFinished('horizon:terminate', new ArrayInput([]), new NullOutput, 0));
        $this->assertSame(now()->getTimestamp(), (int) DB::table('deploy_watch_deployment_servers')->value('restart_requested_at'));
    }

    public function test_a_deployment_that_never_finished_is_reported(): void
    {
        $this->deploy('v1');
        $this->requestRestart();
        $this->travel(61)->minutes();
        $this->startWorker();

        $report = $this->report();

        $this->assertTrue($report['passes']);
        $this->assertSame(['unfinished_deployment'], $this->codes($report));
    }

    public function test_applications_and_environments_do_not_mix(): void
    {
        $this->deploy('v1');
        $this->requestRestart();
        $this->startWorker();
        config(['deploy-watch.app' => 'blog']);
        $this->onServer('web-1');

        $this->assertSame([], $this->report(['--expect' => ['0']])['processes']);
    }

    public function test_a_storage_failure_does_not_stop_the_deployment(): void
    {
        DB::commit();
        Schema::drop('deploy_watch_processes');
        Schema::drop('deploy_watch_deployment_servers');
        Schema::drop('deploy_watch_deployments');

        $this->artisan('deploy-watch:start', ['version' => 'v1'])->assertSuccessful();
        $this->artisan('deploy-watch:finish')->assertSuccessful();
        $this->assertFalse($this->report()['passes']);
    }

    public function test_the_table_output_names_the_problem(): void
    {
        $this->release('v1');
        $this->startWorker();
        $this->travel(10)->seconds();
        $this->deploy('v2');
        $this->finish();

        $this->artisan('deploy-watch:check')->expectsOutputToContain('outdated')->assertFailed();
    }

    private function deploymentStatus(string $version): string
    {
        return DB::table('deploy_watch_deployments')->where('version', $version)->orderByDesc('started_at')->value('status');
    }
}
