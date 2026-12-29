<?php

namespace Paeire\LaravelDeployWatch\Console;

use Illuminate\Console\Command;
use Paeire\LaravelDeployWatch\Contracts\ResolvesVersion;
use Paeire\LaravelDeployWatch\Identity;
use Paeire\LaravelDeployWatch\Store;
use Paeire\LaravelDeployWatch\Support\Text;
use Throwable;

class StartCommand extends Command
{
    use ExplainsFailures;

    protected $signature = 'deploy-watch:start
        {version? : Version being deployed. Resolved from the current code when omitted}
        {--server= : Server that receives the deployment}
        {--no-restart : The change does not affect the queue workers}
        {--rollback : The deployment goes back to an earlier version}
        {--url= : Link to the deployment, with http or https}';

    protected $description = 'Record that a deployment has started on this server';

    public function handle(Store $store, ResolvesVersion $versions, Identity $identity): int
    {
        $version = Text::line($this->argument('version')) ?? Text::line($versions->resolve());

        if ($version === null) {
            $this->say('error', 'The deployed version could not be resolved. Pass it as an argument.');

            return self::FAILURE;
        }

        $url = Text::url($this->option('url'));

        if ($url === null && (string) $this->option('url') !== '') {
            $this->say('error', 'The --url value must be an http or https address of up to 2000 characters.');

            return self::INVALID;
        }

        $server = Text::server($this->option('server')) ?? $identity->server;

        try {
            $store->startDeployment(
                $server,
                $version,
                ! $this->option('no-restart'),
                (bool) $this->option('rollback'),
                array_filter(['url' => $url]),
            );
        } catch (Throwable $exception) {
            $this->say('warn', 'The deployment could not be recorded: '.$this->explain($exception));

            return self::SUCCESS;
        }

        $this->say('info', "Deployment of [{$version}] started on [{$server}].");

        return self::SUCCESS;
    }
}
