<?php

namespace Paeire\LaravelDeployWatch\Checks;

use Paeire\LaravelDeployWatch\Contracts\Check;
use Paeire\LaravelDeployWatch\Finding;
use Paeire\LaravelDeployWatch\ProcessState;
use Paeire\LaravelDeployWatch\Severity;
use Paeire\LaravelDeployWatch\Snapshot;

class WorkerVersions implements Check
{
    public function run(Snapshot $snapshot): iterable
    {
        foreach ($snapshot->processes as $process) {
            if ($process->state === ProcessState::Current) {
                continue;
            }

            yield new Finding(
                $process->state->value,
                $process->state === ProcessState::Finishing ? Severity::Warning : Severity::Error,
                "Worker [{$process->name}] on [{$process->server}]: {$process->reason}",
                $process->server,
                $process->id,
            );
        }
    }
}
