<?php

namespace Paeire\LaravelDeployWatch\Console;

use Illuminate\Console\Command;
use Paeire\LaravelDeployWatch\Store;
use Throwable;

class PruneCommand extends Command
{
    use ExplainsFailures;

    protected $signature = 'deploy-watch:prune
        {--days=365 : Delete the deployments that started more than this many days ago}';

    protected $description = 'Delete old deployments, keeping the ones that the workers are compared with';

    public function handle(Store $store): int
    {
        $days = (string) $this->option('days');

        if (preg_match('/^[1-9]\d{0,4}$/', $days) !== 1) {
            $this->say('error', 'The --days value must be a number of 1 or more.');

            return self::INVALID;
        }

        try {
            $deleted = $store->prune($store->now() - (int) $days * 86400);
        } catch (Throwable $exception) {
            $this->say('error', 'The deployments could not be deleted: '.$this->explain($exception));

            return self::FAILURE;
        }

        $this->say('info', "Deleted {$deleted} deployment(s).");

        return self::SUCCESS;
    }
}
