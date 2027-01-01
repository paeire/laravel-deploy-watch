<?php

namespace Paeire\LaravelDeployWatch\Queue;

final class SerializedReader
{
    private const MAX_DEPTH = 256;

    private const INTEGER = '/^[+-]?\d+$/D';

    private const FLOAT = '/^(-?INF|NAN|[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?)$/D';

    private int $position = 0;

    private int $values = 0;

    private function __construct(
        private readonly string $data,
        private readonly ReadBudget $budget,
    ) {}

    public static function read(string $data, ReadBudget $budget = new ReadBudget): SerializedValue
    {
        $budget->open($data);
        $reader = new self($data, $budget);
        $value = $reader->value(0);

        if ($reader->position !== strlen($data)) {
            throw new UnreadableJob('it has data after its end');
        }

        $budget->close();

        return $value;
    }

    private function value(int $depth): SerializedValue
    {
        if ($depth > self::MAX_DEPTH) {
            throw new JobTooLarge;
        }

        $this->budget->spend();
        $this->values++;

        $type = $this->take(2);

        return match ($type) {
            'N;' => new SerializedValue('null'),
            'b:' => new SerializedValue('bool', $this->scalar('/^[01]$/D') === '1'),
            'i:' => new SerializedValue('int', (int) $this->scalar(self::INTEGER)),
            'd:' => new SerializedValue('float', $this->float($this->scalar(self::FLOAT))),
            's:' => new SerializedValue('string', $this->string(';')),
            'a:' => $this->members(new SerializedValue('array'), $depth),
            'O:' => $this->members(new SerializedValue('object', class: $this->string(':')), $depth),
            'C:' => $this->custom(new SerializedValue('custom', class: $this->string(':'))),
            'E:' => $this->enum($this->string(';')),
            'r:', 'R:' => $this->reference(),
            default => throw new UnreadableJob('its format is not valid'),
        };
    }

    private function members(SerializedValue $parent, int $depth): SerializedValue
    {
        $count = $this->length(':');
        $this->expect('{');

        for ($index = 0; $index < $count; $index++) {
            $key = match ($this->take(2)) {
                'i:' => (int) $this->scalar(self::INTEGER),
                's:' => $this->string(';'),
                default => throw new UnreadableJob('its format is not valid'),
            };

            $parent->items[$key] = $this->value($depth + 1);
        }

        $this->expect('}');

        return $parent;
    }

    private function custom(SerializedValue $value): SerializedValue
    {
        $length = $this->length(':');
        $this->expect('{');
        $this->take($length);
        $this->expect('}');

        return $value;
    }

    private function enum(string $name): SerializedValue
    {
        [$class, $case] = array_pad(explode(':', $name, 2), 2, '');

        return new SerializedValue('enum', $case, $class);
    }

    private function reference(): SerializedValue
    {
        $target = $this->length(';');

        if ($target < 1 || $target >= $this->values) {
            throw new UnreadableJob('its format is not valid');
        }

        return new SerializedValue('reference', $target);
    }

    private function scalar(string $pattern): string
    {
        $value = $this->until(';');

        if (preg_match($pattern, $value) !== 1) {
            throw new UnreadableJob('its format is not valid');
        }

        return $value;
    }

    private function string(string $end): string
    {
        $length = $this->length(':');
        $this->expect('"');
        $value = $this->take($length);
        $this->expect('"'.$end);

        return $value;
    }

    private function float(string $value): float
    {
        return match ($value) {
            'INF' => INF,
            '-INF' => -INF,
            'NAN' => NAN,
            default => (float) $value,
        };
    }

    private function length(string $end): int
    {
        $length = $this->until($end);

        if (preg_match('/^\d{1,12}$/D', $length) !== 1) {
            throw new UnreadableJob('its format is not valid');
        }

        return (int) $length;
    }

    private function until(string $end): string
    {
        $found = strpos($this->data, $end, min($this->position, strlen($this->data)));

        if ($found === false) {
            throw new UnreadableJob('it is incomplete');
        }

        $value = substr($this->data, $this->position, $found - $this->position);
        $this->position = $found + 1;

        return $value;
    }

    private function take(int $length): string
    {
        if ($length > strlen($this->data) - $this->position) {
            throw new UnreadableJob('it is incomplete');
        }

        $value = substr($this->data, $this->position, $length);
        $this->position += $length;

        return $value;
    }

    private function expect(string $text): void
    {
        if ($this->take(strlen($text)) !== $text) {
            throw new UnreadableJob('its format is not valid');
        }
    }
}
