<?php

namespace Paeire\LaravelDeployWatch\Checks;

use Paeire\LaravelDeployWatch\Contracts\Check;
use Paeire\LaravelDeployWatch\DeploymentStatus;
use Paeire\LaravelDeployWatch\Finding;
use Paeire\LaravelDeployWatch\Severity;
use Paeire\LaravelDeployWatch\Snapshot;

class OpenDeployments implements Check
{
    public function run(Snapshot $snapshot): iterable
    {
        $targets = $snapshot->version === null ? [] : $snapshot->targets->whereNotNull()->pluck('id')->all();

        foreach ($snapshot->deployments->groupBy('server')->map->first() as $deployment) {
            $severity = in_array($deployment->id, $targets, true) ? Severity::Error : Severity::Warning;

            if ($deployment->status === DeploymentStatus::Failed->value) {
                $step = $deployment->failed_step === null ? '' : " at [{$deployment->failed_step}]";

                yield new Finding(
                    'failed_deployment',
                    $severity,
                    "The deployment of [{$deployment->version}] on [{$deployment->server}] failed{$step}.",
                    $deployment->server,
                );
            }

            if ($deployment->status !== DeploymentStatus::Running->value) {
                continue;
            }

            if ($snapshot->now - $deployment->started_at > $snapshot->deploymentTimeout) {
                yield new Finding(
                    'unfinished_deployment',
                    Severity::Warning,
                    "The deployment of [{$deployment->version}] on [{$deployment->server}] was never finished.",
                    $deployment->server,
                );
            }

            if ($deployment->restarts_workers && $deployment->restart_requested_at === null) {
                yield new Finding(
                    'restart_not_requested',
                    $severity,
                    "[{$deployment->version}] is being deployed on [{$deployment->server}], but its workers have not been asked to restart yet.",
                    $deployment->server,
                );
            }
        }
    }
}
