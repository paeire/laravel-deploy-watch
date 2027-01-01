<?php

namespace Paeire\LaravelDeployWatch\Queue;

use Closure;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Database\ModelIdentifier;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Support\Str;
use Laravel\SerializableClosure\SerializableClosure;
use Paeire\LaravelDeployWatch\Severity;
use Paeire\LaravelDeployWatch\Support\Text;
use ReflectionClass;
use ReflectionEnum;
use Throwable;

class JobInspector
{
    private const MAX_PROBLEMS = 20;

    private const MAX_NAME = 500;

    private const NAME = '/^[a-zA-Z_\x80-\xff][\w\x80-\xff]*(\\\\[a-zA-Z_\x80-\xff][\w\x80-\xff]*)*$/D';

    private array $classes = [];

    private array $shapes = [];

    public function __construct(
        private readonly Container $container,
        private readonly array $ignored = [],
    ) {}

    public function review(string $body): JobReview
    {
        if (strlen($body) > ReadBudget::BYTES) {
            return new JobReview('unknown', [$this->tooLarge()]);
        }

        $payload = json_decode($body, true);

        if (! is_array($payload) || ! is_string($payload['job'] ?? null)) {
            return new JobReview('unknown', [$this->error('unreadable_job', 'its payload is not valid')]);
        }

        $class = $payload['data']['commandName'] ?? null;
        $class = is_string($class) ? $class : Str::before($payload['job'], '@');
        $display = $payload['displayName'] ?? null;
        $display = Text::line(is_string($display) ? $display : $class) ?? 'unknown';

        if ($this->isIgnored($class)) {
            return new JobReview($display, ignored: true);
        }

        [$handler, $method] = Str::parseCallback($payload['job'], 'fire');
        $problems = $this->callable($handler, (string) $method);

        if ($problems === [] && $handler === CallQueuedHandler::class) {
            $problems = $this->command($payload['data']['command'] ?? null);
        }

        return new JobReview($display, $this->summarize($problems));
    }

    private function summarize(array $problems): array
    {
        $unique = collect($problems)
            ->unique('reason')
            ->sortBy(fn (JobProblem $problem) => $problem->severity === Severity::Error ? 0 : 1)
            ->values();

        if ($unique->count() <= self::MAX_PROBLEMS) {
            return $unique->all();
        }

        return [
            ...$unique->take(self::MAX_PROBLEMS),
            new JobProblem('more_problems', $unique->get(self::MAX_PROBLEMS)->severity, 'it has more problems than the ones listed here'),
        ];
    }

    private function command(mixed $command): array
    {
        if (! is_string($command)) {
            return [$this->error('unreadable_job', 'it does not include its command')];
        }

        $budget = new ReadBudget;

        try {
            $data = str_starts_with($command, 'O:') ? $command : $this->decrypt($command, $budget);

            return $this->job(SerializedReader::read($data, $budget), $budget);
        } catch (UnreadableJob $exception) {
            return [$this->error('unreadable_job', "its command could not be read because {$exception->getMessage()}")];
        } catch (JobTooLarge) {
            return [$this->tooLarge()];
        }
    }

    private function decrypt(string $command, ReadBudget $budget): string
    {
        try {
            $data = (string) $this->container->make(Encrypter::class)->decrypt($command, false);
        } catch (Throwable) {
            throw new UnreadableJob('it cannot be decrypted with the current APP_KEY');
        }

        return SerializedReader::read($data, $budget)->text() ?? throw new UnreadableJob('its format is not valid');
    }

    private function job(SerializedValue $job, ReadBudget $budget): array
    {
        if ($job->type !== 'object') {
            return [$this->error('unreadable_job', 'its command is not an object')];
        }

        $problems = $this->value($job, $budget);

        $class = (string) $job->class;

        if (! $this->isIgnored($class) && $this->failure($class) === null && ! $this->canRun($class)) {
            $problems[] = $this->error('missing_method', "[{$class}] has no handle method");
        }

        return $problems;
    }

    private function value(SerializedValue $value, ReadBudget $budget): array
    {
        if ($value->type === 'enum') {
            return $this->enumeration($value);
        }

        if ($value->class === null) {
            return $this->members($value, $budget);
        }

        if ($this->isIgnored($value->class)) {
            return [];
        }

        if (($failure = $this->failure($value->class)) !== null) {
            return [$failure];
        }

        if ($value->type === 'custom') {
            return [new JobProblem('format_not_checked', Severity::Warning, "it stores [{$value->class}] in its own format, which was not checked")];
        }

        if ($value->class === SerializableClosure::class) {
            return [new JobProblem('closure_not_checked', Severity::Warning, 'it carries a closure, and the code inside it was not checked')];
        }

        $class = new ReflectionClass($value->class);

        if ($class->isAbstract() || $class->isEnum()) {
            return [$this->error('missing_class', "[{$value->class}] can no longer be created")];
        }

        $this->shapes[$value->class] ??= new ClassShape($class, $this->modelOf(...), fn (string $name) => $this->failure($name) === null);

        return [
            ...$this->shapes[$value->class]->compare($value),
            ...$this->references($value, $budget),
            ...$this->members($value, $budget),
        ];
    }

    private function members(SerializedValue $value, ReadBudget $budget): array
    {
        $problems = [];

        foreach ($value->items as $item) {
            if ($item->items !== [] || $item->class !== null) {
                array_push($problems, ...$this->value($item, $budget));
            }
        }

        return $problems;
    }

    private function references(SerializedValue $value, ReadBudget $budget): array
    {
        if ($value->class === ModelIdentifier::class) {
            $model = $this->modelName($value);
            $failure = $model === null || $this->isIgnored($model) ? null : $this->failure($model);

            return $failure === null ? [] : [$failure];
        }

        if ($value->class === CallQueuedListener::class) {
            $listener = $value->property('class')?->text();

            return $listener === null || $this->isIgnored($listener)
                ? []
                : $this->callable($listener, $value->property('method')?->text() ?? 'handle');
        }

        $problems = [];

        foreach ($value->property('chained')->items ?? [] as $next) {
            if (str_starts_with((string) $next->text(), 'O:')) {
                array_push($problems, ...$this->nested((string) $next->text(), $budget));
            }
        }

        return $problems;
    }

    private function nested(string $data, ReadBudget $budget): array
    {
        $job = SerializedReader::read($data, $budget);
        $budget->open('');
        $problems = $this->job($job, $budget);
        $budget->close();

        return $problems;
    }

    private function enumeration(SerializedValue $value): array
    {
        $class = (string) $value->class;

        if ($this->isIgnored($class)) {
            return [];
        }

        if (($failure = $this->failure($class)) !== null) {
            return [$failure];
        }

        return enum_exists($class) && (new ReflectionEnum($class))->hasCase((string) $value->value)
            ? []
            : [$this->error('missing_class', "[{$class}::".Text::line((string) $value->value).'] no longer exists')];
    }

    private function callable(string $class, string $method): array
    {
        if (($failure = $this->failure($class)) !== null) {
            return [$failure];
        }

        return method_exists($class, $method) || method_exists($class, '__call')
            ? []
            : [$this->error('missing_method', "[{$class}::".Text::line($method).'] no longer exists')];
    }

    private function canRun(string $class): bool
    {
        if (method_exists($class, 'handle') || method_exists($class, '__invoke') || method_exists($class, '__call')) {
            return true;
        }

        $dispatcher = $this->container->make(Dispatcher::class);

        return Closure::bind(fn (): bool => isset($this->handlers[$class]), $dispatcher, $dispatcher)();
    }

    private function modelOf(SerializedValue $identifier): ?string
    {
        $model = $this->modelName($identifier);

        return $identifier->property('id')?->type === 'array' || $model === null || $this->failure($model) !== null
            ? null
            : $model;
    }

    private function modelName(SerializedValue $identifier): ?string
    {
        $name = $identifier->property('class')?->text();

        return $name === null ? null : (Relation::getMorphedModel($name) ?? $name);
    }

    private function failure(string $class): ?JobProblem
    {
        $class = ltrim($class, '\\');

        if (strlen($class) > self::MAX_NAME || preg_match(self::NAME, $class) !== 1 || Str::startsWith(Str::lower($class), 'facades\\')) {
            return $this->error('missing_class', '['.Text::line($class).'] is not a class that can be stored in a job');
        }

        if (! array_key_exists($class, $this->classes)) {
            $this->classes[$class] = $this->load($class);
        }

        return $this->classes[$class];
    }

    private function load(string $class): ?JobProblem
    {
        try {
            return class_exists($class) ? null : $this->error('missing_class', "[{$class}] no longer exists");
        } catch (Throwable $exception) {
            if (str_contains($exception->getMessage(), 'Failed to open stream')) {
                return $this->error('broken_class', "[{$class}] could not be loaded because a file is missing or cannot be read. If you removed the class, run composer dump-autoload");
            }

            return $this->error('broken_class', "[{$class}] could not be loaded: ".class_basename($exception));
        }
    }

    private function tooLarge(): JobProblem
    {
        return new JobProblem('job_not_checked', Severity::Warning, 'it is too large to be checked');
    }

    private function isIgnored(string $class): bool
    {
        return Str::is($this->ignored, ltrim($class, '\\'));
    }

    private function error(string $code, string $reason): JobProblem
    {
        return new JobProblem($code, Severity::Error, $reason);
    }
}
