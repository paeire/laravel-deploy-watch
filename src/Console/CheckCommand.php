<?php

namespace Paeire\LaravelDeployWatch\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Paeire\LaravelDeployWatch\Finding;
use Paeire\LaravelDeployWatch\Identity;
use Paeire\LaravelDeployWatch\Inspector;
use Paeire\LaravelDeployWatch\Report;
use Paeire\LaravelDeployWatch\Severity;
use Paeire\LaravelDeployWatch\Support\Text;
use Paeire\LaravelDeployWatch\WatchedProcess;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class CheckCommand extends Command
{
    use ExplainsFailures;

    protected $signature = 'deploy-watch:check
        {version? : Version that must be the latest deployment of this server}
        {--wait=0 : Seconds to wait for every worker to be current}
        {--expect=* : Minimum number of workers, as 2 or queue:2}
        {--server=* : Only check these servers}
        {--strict : Fail on warnings too, such as a worker finishing a job}
        {--json : Print the report as JSON}';

    protected $description = 'Fail when a queue worker is not running the deployed version';

    public function handle(Inspector $inspector, Identity $identity): int
    {
        try {
            $expected = $this->expected();
            $wait = $this->wait();
        } catch (InvalidArgumentException $exception) {
            $this->say('error', $exception->getMessage());

            return self::INVALID;
        }

        try {
            $servers = array_values(array_filter(array_map(Text::server(...), (array) $this->option('server'))));
            $version = Text::line($this->argument('version'));
            $report = $this->inspect($wait, fn () => $inspector->inspect($expected, $servers, $version, $identity->server));
        } catch (Throwable $exception) {
            return $this->unavailable($exception);
        }

        $strict = (bool) $this->option('strict');

        $this->option('json')
            ? $this->output->writeln(json_encode($report->toArray($strict), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW)
            : $this->render($report, $strict);

        return $report->passes($strict) ? self::SUCCESS : self::FAILURE;
    }

    private function inspect(int $remaining, callable $inspect): Report
    {
        while (true) {
            $report = $inspect();

            if (($report->passes() && ! $report->hasFinishingWorkers()) || $remaining <= 0) {
                return $report;
            }

            Sleep::for(1)->second();
            $remaining--;
        }
    }

    private function wait(): int
    {
        $wait = (string) $this->option('wait');

        if (preg_match('/^\d{1,6}$/', $wait) !== 1) {
            throw new InvalidArgumentException("The --wait value [{$wait}] must be a number of seconds.");
        }

        return (int) $wait;
    }

    private function expected(): array
    {
        $expected = [];

        foreach ((array) $this->option('expect') as $value) {
            if (preg_match('/^(?:(.+):)?(\d{1,6})$/', (string) $value, $matches) !== 1) {
                throw new InvalidArgumentException("The --expect value [{$value}] must look like 2 or queue:2.");
            }

            $expected[Text::line($matches[1], Text::NAME) ?? '*'] = (int) $matches[2];
        }

        return $expected ?: ['*' => 1];
    }

    private function render(Report $report, bool $strict): void
    {
        if ($report->snapshot->processes->isNotEmpty()) {
            $this->table(
                ['Server', 'Connection', 'Queue', 'Running', 'Deployed', 'State'],
                $report->snapshot->processes->map(fn (WatchedProcess $process) => array_map(Text::escape(...), [
                    $process->server,
                    $process->connection ?? '-',
                    $process->name,
                    $process->version ?? '-',
                    $process->expectedVersion ?? '-',
                    str_replace('_', ' ', $process->state->value),
                ]))->all(),
            );
        }

        $report->findings->each(fn (Finding $finding) => $finding->severity === Severity::Error
            ? $this->say('error', $finding->message)
            : $this->say('warn', $finding->message));

        if ($report->passes($strict)) {
            $this->say('info', $report->findings->isEmpty()
                ? 'Every worker is running the deployed version.'
                : 'No errors found.');
        }
    }

    private function unavailable(Throwable $exception): int
    {
        if ($this->option('json')) {
            $this->output->writeln(json_encode([
                'schema' => Report::SCHEMA,
                'passes' => false,
                'error' => $this->explain($exception),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        } else {
            $this->say('error', 'The workers could not be checked: '.$this->explain($exception));
        }

        return self::FAILURE;
    }
}
