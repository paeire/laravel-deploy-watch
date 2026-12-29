<?php

namespace Paeire\LaravelDeployWatch\Console;

use Illuminate\Console\Command;
use Paeire\LaravelDeployWatch\Identity;
use Paeire\LaravelDeployWatch\Store;
use Paeire\LaravelDeployWatch\Support\Text;
use Throwable;

class FinishCommand extends Command
{
    use ExplainsFailures;

    protected $signature = 'deploy-watch:finish
        {--server= : Server that received the deployment}
        {--failed : The deployment failed}
        {--step= : Step that failed}';

    protected $description = 'Record that the deployment on this server has finished';

    public function handle(Store $store, Identity $identity): int
    {
        $server = Text::server($this->option('server')) ?? $identity->server;
        $failed = $this->option('failed') || $this->option('step') !== null;

        try {
            $deployment = $store->finishDeployment($server, Text::line($this->option('step')), $failed);
        } catch (Throwable $exception) {
            $this->say('warn', 'The deployment could not be recorded: '.$this->explain($exception));

            return self::SUCCESS;
        }

        if ($deployment === null) {
            $this->say('warn', "There is no deployment in progress on [{$server}].");

            return self::SUCCESS;
        }

        $this->say('info', "Deployment of [{$deployment->version}] on [{$server}]: {$deployment->status}.");

        return self::SUCCESS;
    }
}
