<?php

namespace Paeire\LaravelDeployWatch\Queue;

use Closure;
use Illuminate\Contracts\Database\ModelIdentifier;
use Illuminate\Queue\SerializesModels;
use Paeire\LaravelDeployWatch\Severity;
use Paeire\LaravelDeployWatch\Support\Text;
use ReflectionClass;
use ReflectionProperty;

final class ClassShape
{
    private readonly bool $restoresModels;

    private readonly bool $restoresItself;

    private readonly bool $fillsItself;

    private readonly array $properties;

    private array $assigned = [];

    public function __construct(
        private readonly ReflectionClass $class,
        private readonly Closure $modelOf,
        private readonly Closure $loads,
    ) {
        $this->restoresModels = $this->comesFromTrait('__unserialize');
        $this->restoresItself = $this->isInternal() || ($class->hasMethod('__unserialize') && ! $this->restoresModels);
        $this->fillsItself = $class->hasMethod('__wakeup')
            || $class->hasMethod('__sleep')
            || ($class->hasMethod('__serialize') && ! $this->comesFromTrait('__serialize'));
        $this->properties = $this->restoresItself ? [] : $this->readProperties();
    }

    public function compare(SerializedValue $value): array
    {
        if ($this->restoresItself) {
            return [];
        }

        if (! $this->restoresModels && $this->properties !== [] && ! $value->hasValidNames()) {
            return [new JobProblem('unreadable_job', Severity::Error, "it stores [{$this->class->getName()}] with a property name that is not valid")];
        }

        $problems = [];
        $unknown = $value->items;

        foreach ($this->properties as $property) {
            $key = $this->keyFor($property, $value);

            if ($key === null) {
                $problems[] = $this->missing($property, $value);

                continue;
            }

            unset($unknown[$key]);

            if (! $this->accepts($property, $value->items[$key])) {
                $problems[] = new JobProblem(
                    'changed_property',
                    Severity::Error,
                    "it stores {$this->describe($value->items[$key])} in [{$this->nameOf($property)}], which now only accepts [{$property->getType()}]",
                );
            }
        }

        foreach (array_keys($unknown) as $key) {
            $name = SerializedValue::plainName((string) $key);

            if (! $this->isKnown($name)) {
                $problems[] = new JobProblem(
                    'removed_property',
                    Severity::Warning,
                    'it stores a value for ['.$this->class->getName().'::$'.Text::line($name).'], which no longer exists',
                );
            }
        }

        return array_values(array_filter($problems));
    }

    private function missing(ReflectionProperty $property, SerializedValue $value): ?JobProblem
    {
        if ($this->restoresModels && $value->property($property->getName()) !== null) {
            return new JobProblem(
                'changed_property',
                Severity::Error,
                "the visibility of [{$this->nameOf($property)}] changed, so its value would be lost",
            );
        }

        if ($this->fillsItself || ! $this->isRequired($property)) {
            return null;
        }

        return new JobProblem(
            'missing_property',
            Severity::Error,
            "it has no value for [{$this->nameOf($property)}], and the constructor does not run again for a job that is already waiting",
        );
    }

    private function isRequired(ReflectionProperty $property): bool
    {
        if ($property->isPromoted()) {
            return $property->hasType() || ! $this->restoresModels;
        }

        return ! $property->hasDefaultValue() && $this->isAssignedByConstructor($property);
    }

    private function accepts(ReflectionProperty $property, SerializedValue $value): bool
    {
        if ($this->restoresModels && $value->type === 'object' && $value->class === ModelIdentifier::class) {
            $model = ($this->modelOf)($value);

            if ($model === null) {
                return true;
            }

            $value = new SerializedValue('object', class: $model);
        }

        if ($value->class !== null && ! ($this->loads)($value->class)) {
            return true;
        }

        return PropertyType::accepts($property, $value, $this->restoresModels);
    }

    private function keyFor(ReflectionProperty $property, SerializedValue $value): string|int|null
    {
        $name = $property->getName();

        if ($this->restoresModels) {
            $key = match (true) {
                $property->isPrivate() => "\0{$this->class->getName()}\0{$name}",
                $property->isProtected() => "\0*\0{$name}",
                default => $name,
            };

            return array_key_exists($key, $value->items) ? $key : null;
        }

        foreach (array_keys($value->items) as $key) {
            if (SerializedValue::plainName((string) $key) === $name) {
                return $key;
            }
        }

        return null;
    }

    private function describe(SerializedValue $value): string
    {
        return $value->class === null ? "a value of type [{$value->type}]" : '['.Text::line($value->class).']';
    }

    private function nameOf(ReflectionProperty $property): string
    {
        return $property->getDeclaringClass()->getName().'::$'.$property->getName();
    }

    private function isKnown(string $name): bool
    {
        foreach ($this->properties as $property) {
            if ($property->getName() === $name) {
                return true;
            }
        }

        return $this->class->getAttributes('AllowDynamicProperties') !== [] || $this->class->getName() === 'stdClass';
    }

    private function readProperties(): array
    {
        $properties = [];

        for ($class = $this->class; $class !== false; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                $virtual = method_exists($property, 'isVirtual') && $property->isVirtual();
                $name = $property->isPrivate() ? $class->getName().'::'.$property->getName() : $property->getName();

                if (! $property->isStatic() && ! $virtual) {
                    $properties[$name] ??= $property;
                }
            }

            if ($this->restoresModels) {
                break;
            }
        }

        return $properties;
    }

    private function isInternal(): bool
    {
        for ($class = $this->class; $class !== false; $class = $class->getParentClass()) {
            if ($class->isInternal()) {
                return true;
            }
        }

        return false;
    }

    private function comesFromTrait(string $method): bool
    {
        return $this->class->hasMethod($method)
            && $this->class->getMethod($method)->getFileName() === (new ReflectionClass(SerializesModels::class))->getFileName();
    }

    private function isAssignedByConstructor(ReflectionProperty $property): bool
    {
        $class = $property->getDeclaringClass()->getName();
        $this->assigned[$class] ??= ConstructorAssignments::of($property->getDeclaringClass());

        return in_array($property->getName(), $this->assigned[$class], true);
    }
}
