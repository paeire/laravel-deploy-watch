<?php

namespace Paeire\LaravelDeployWatch\Checks;

use Paeire\LaravelDeployWatch\Contracts\Check;
use Paeire\LaravelDeployWatch\Finding;
use Paeire\LaravelDeployWatch\Severity;
use Paeire\LaravelDeployWatch\Snapshot;

class ExpectedDeployment implements Check
{
    public function run(Snapshot $snapshot): iterable
    {
        if ($snapshot->version === null) {
            return;
        }

        foreach ($snapshot->targets as $server => $deployment) {
            if ($deployment?->version === $snapshot->version) {
                continue;
            }

            $found = $deployment === null ? 'there is none' : "the latest one is [{$deployment->version}]";

            yield new Finding(
                'unexpected_deployment',
                Severity::Error,
                "The deployment of [{$snapshot->version}] was not recorded on [{$server}]: {$found}. Check the output of deploy-watch:start.",
                (string) $server,
            );
        }
    }
}
