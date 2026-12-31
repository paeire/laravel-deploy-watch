<?php

namespace Paeire\LaravelDeployWatch\Console;

use Illuminate\Console\Command;
use Paeire\LaravelDeployWatch\Queue\JobInspector;
use Paeire\LaravelDeployWatch\Queue\QueueFinding;
use Paeire\LaravelDeployWatch\Queue\QueueInspector;
use Paeire\LaravelDeployWatch\Queue\QueueReader;
use Paeire\LaravelDeployWatch\Queue\QueueReport;
use Paeire\LaravelDeployWatch\Queue\QueueSummary;
use Paeire\LaravelDeployWatch\Queue\QueueUnavailable;
use Paeire\LaravelDeployWatch\Severity;
use Paeire\LaravelDeployWatch\Store;
use Paeire\LaravelDeployWatch\Support\Text;
use Symfony\Component\Console\Output\OutputInterface;

class QueueCommand extends Command
{
    use ExplainsFailures;

    protected $signature = 'deploy-watch:queue
        {--connection=* : Only check these queue connections}
        {--queue=* : Only check these queues}
        {--ignore=* : Skip these classes, as App\\Jobs\\Old or App\\Old\\*}
        {--limit=10000 : Maximum number of jobs to check in each queue}
        {--strict : Fail on warnings too, such as a queue that could not be checked}
        {--json : Print the report as JSON}';

    protected $description = 'Fail when a job that is already waiting could not be loaded with this code';

    public function handle(): int
    {
        $limit = (string) $this->option('limit');

        if (preg_match('/^[1-9]\d{0,8}$/D', $limit) !== 1) {
            $this->say('error', "The --limit value [{$limit}] must be a number of jobs.");

            return self::INVALID;
        }

        $ignored = [...(array) config('deploy-watch.ignored_jobs'), ...$this->values('ignore')];
        $inspector = new QueueInspector(
            $this->laravel->make(QueueReader::class),
            new JobInspector($this->laravel, array_map(fn (string $class) => ltrim($class, '\\'), $ignored)),
            fn () => $this->laravel->make(Store::class)->queueNames(),
        );

        try {
            $report = $inspector->inspect($this->values('connection'), $this->values('queue'), (int) $limit);
        } catch (QueueUnavailable $exception) {
            return $this->unavailable($exception);
        }

        $strict = (bool) $this->option('strict');

        $this->option('json') ? $this->json($report->toArray($strict)) : $this->render($report, $strict);

        return $report->passes($strict) ? self::SUCCESS : self::FAILURE;
    }

    private function values(string $option): array
    {
        return array_values(array_filter(array_map(strval(...), (array) $this->option($option)), fn (string $value) => $value !== ''));
    }

    private function render(QueueReport $report, bool $strict): void
    {
        if ($report->queues->isNotEmpty()) {
            $this->table(
                ['Connection', 'Queue', 'Waiting', 'Delayed', 'Reserved', 'Would fail'],
                $report->queues->map(fn (QueueSummary $queue) => [
                    Text::escape((string) Text::line($queue->connection)),
                    Text::escape((string) Text::line($queue->queue)),
                    ...array_values($queue->counts),
                    $queue->failing,
                ])->all(),
            );
        }

        $report->findings->each(fn (QueueFinding $finding) => $this->say(
            $finding->severity === Severity::Error ? 'error' : 'warn',
            (string) Text::line($finding->message, Text::NAME),
        ));

        if ($report->skipped !== []) {
            $this->say('info', 'Not checked, because they could not be read and no worker reported them: '.implode(', ', array_map(Text::line(...), $report->skipped)).'.');
        }

        if (! $report->passes($strict)) {
            return;
        }

        $this->say('info', match (true) {
            ! $report->isComplete() => "No errors found in the {$report->checked()} job(s) that could be checked.",
            $report->findings->isEmpty() => "Every waiting job can be loaded with this code. Checked: {$report->checked()}.",
            default => "No errors found. Checked: {$report->checked()}.",
        });
    }

    private function unavailable(QueueUnavailable $exception): int
    {
        $reason = $this->explain($exception->cause);

        $this->option('json')
            ? $this->json(['schema' => QueueReport::SCHEMA, 'passes' => false, 'error' => $reason])
            : $this->say('error', "The jobs of [{$exception->connection}] could not be checked: {$reason}");

        return self::FAILURE;
    }

    private function json(array $report): void
    {
        $this->output->writeln(
            json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            OutputInterface::OUTPUT_RAW,
        );
    }
}
