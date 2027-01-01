<?php

namespace Paeire\LaravelDeployWatch\Queue;

use Closure;
use Illuminate\Support\Collection;
use Paeire\LaravelDeployWatch\Severity;
use Throwable;

class QueueInspector
{
    private const MAX_FINDINGS = 200;

    private array $summaries = [];

    private array $problems = [];

    private array $notes = [];

    private array $skipped = [];

    private array $places = [];

    private ?Severity $hidden = null;

    public function __construct(
        private readonly QueueReader $reader,
        private readonly JobInspector $jobs,
        private readonly Closure $reportedQueues,
    ) {}

    public function inspect(array $connections, array $queues, int $limit): QueueReport
    {
        $reported = $this->reported();
        $needed = $this->expand($connections ?: [$this->reader->defaultConnection(), ...array_map(strval(...), array_keys($reported))]);

        foreach ($needed as $connection) {
            $this->needed($connection, $queues, $reported[$connection] ?? [], $limit);
        }

        if ($connections === []) {
            foreach (array_diff($this->expand($this->reader->configured()), $needed) as $connection) {
                $this->optional($connection, $queues, $limit);
            }
        }

        if ($this->summaries === [] && $this->notes === []) {
            $this->note('nothing_to_check', 'No queue connection keeps jobs waiting, so there was nothing to check. Use --connection if your workers use another one.');
        }

        return new QueueReport(collect($this->summaries), $this->findings(), $this->skipped);
    }

    private function expand(array $connections): array
    {
        return collect($connections)
            ->flatMap(fn (string $connection) => $this->reader->expand($connection))
            ->unique()
            ->values()
            ->all();
    }

    private function needed(string $connection, array $queues, array $reported, int $limit): void
    {
        if (! $this->reader->exists($connection)) {
            $this->note('queue_not_checked', "The queue connection [{$connection}] is not in config/queue.php, so its jobs were not checked.");

            return;
        }

        try {
            if (! $this->reader->keepsJobs($connection)) {
                return;
            }

            if (! $this->reader->supports($connection)) {
                $this->note('queue_not_checked', "The jobs of [{$connection}] were not checked, because its driver does not let them be listed.");

                return;
            }

            $names = $queues ?: [$this->reader->defaultName($connection), ...$reported, ...$this->reader->names($connection)];

            if ($queues === [] && ! $this->reader->listsNames($connection)) {
                $this->note('queues_not_listed', "The queues of [{$connection}] cannot be listed in a Redis cluster, so only the known ones were checked. Use --queue to name the others.");
            }

            $this->queues($connection, $names, $limit);
        } catch (Throwable $exception) {
            throw new QueueUnavailable($connection, $exception);
        }
    }

    private function optional(string $connection, array $queues, int $limit): void
    {
        try {
            if (! $this->reader->keepsJobs($connection)) {
                return;
            }

            $names = $this->reader->supports($connection) && $this->reader->listsNames($connection)
                ? $this->reader->names($connection)
                : null;
        } catch (Throwable) {
            $names = null;
        }

        if ($names === null) {
            $this->skipped[] = $connection;

            return;
        }

        try {
            $this->queues($connection, $queues === [] ? $names : array_intersect($names, $queues), $limit);
        } catch (Throwable $exception) {
            throw new QueueUnavailable($connection, $exception);
        }
    }

    private function queues(string $connection, array $names, int $limit): void
    {
        $names = array_unique($names);
        sort($names, SORT_STRING);

        foreach ($names as $name) {
            $place = $this->reader->place($connection).':'.$name;

            if (! isset($this->places[$place])) {
                $this->places[$place] = true;
                $this->queue($connection, $name, $limit);
            }
        }
    }

    private function queue(string $connection, string $queue, int $limit): void
    {
        $this->summaries[] = $summary = new QueueSummary($connection, $queue);

        foreach ($this->reader->jobs($connection, $queue, $limit) as $state => $payload) {
            if ($summary->checked() >= $limit) {
                $summary->complete = false;
                $this->note('queue_partly_checked', "Only {$limit} jobs of [{$summary->name()}] were checked. Use --limit to check more.");

                return;
            }

            $summary->counts[$state]++;
            $this->job($summary, $this->jobs->review($payload));
        }
    }

    private function job(QueueSummary $summary, JobReview $review): void
    {
        if ($review->ignored) {
            $summary->ignored++;

            return;
        }

        foreach ($review->problems as $problem) {
            $key = hash('xxh128', serialize([$review->job, $problem->code, $problem->reason]));

            if (! isset($this->problems[$key]) && count($this->problems) >= self::MAX_FINDINGS) {
                $this->hidden = $this->hidden === Severity::Error ? $this->hidden : $problem->severity;

                continue;
            }

            $this->problems[$key] ??= ['job' => $review->job, 'problem' => $problem, 'jobs' => 0, 'queues' => []];
            $this->problems[$key]['jobs']++;
            $this->problems[$key]['queues'][$summary->name()] = true;
        }

        if (collect($review->problems)->contains('severity', Severity::Error)) {
            $summary->failing++;
        }
    }

    private function findings(): Collection
    {
        return collect($this->problems)
            ->map(function (array $group): QueueFinding {
                $queues = array_map(strval(...), array_keys($group['queues']));
                $count = $group['jobs'] === 1 ? '1 job' : "{$group['jobs']} jobs";

                return new QueueFinding(
                    $group['problem']->code,
                    $group['problem']->severity,
                    "{$count} of [{$group['job']}] on [".implode(', ', $queues)."]: {$group['problem']->reason}.",
                    $group['job'],
                    $group['jobs'],
                    $queues,
                );
            })
            ->sortBy(fn (QueueFinding $finding) => $finding->severity === Severity::Error ? 0 : 1)
            ->values()
            ->concat($this->hidden === null ? [] : [new QueueFinding('more_findings', $this->hidden, 'There are more findings than the '.self::MAX_FINDINGS.' listed here.')])
            ->concat($this->notes);
    }

    private function note(string $code, string $message): void
    {
        $this->notes[] = new QueueFinding($code, Severity::Warning, $message);
    }

    private function reported(): array
    {
        try {
            return ($this->reportedQueues)();
        } catch (Throwable) {
            $this->note('workers_not_read', 'The queues that your workers reported could not be read, so one of them may be missing here.');

            return [];
        }
    }
}
