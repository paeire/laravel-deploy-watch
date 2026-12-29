<?php

namespace Paeire\LaravelDeployWatch\Checks;

use Paeire\LaravelDeployWatch\Contracts\Check;
use Paeire\LaravelDeployWatch\Finding;
use Paeire\LaravelDeployWatch\ProcessState;
use Paeire\LaravelDeployWatch\Severity;
use Paeire\LaravelDeployWatch\Snapshot;
use Paeire\LaravelDeployWatch\WatchedProcess;

class ExpectedWorkers implements Check
{
    public function run(Snapshot $snapshot): iterable
    {
        $alive = $snapshot->processes->filter(
            fn (WatchedProcess $process) => $process->type === 'worker' && $process->state !== ProcessState::Silent
        );

        foreach ($snapshot->expected as $queue => $minimum) {
            $found = $queue === '*'
                ? $alive->count()
                : $alive->filter(fn (WatchedProcess $process) => $process->name === (string) $queue)->count();

            if ($found < $minimum) {
                $target = $queue === '*' ? 'in total' : "on queue [{$queue}]";

                yield new Finding(
                    'missing_workers',
                    Severity::Error,
                    "Expected at least {$minimum} running worker(s) {$target}, found {$found}.",
                );
            }
        }
    }
}
