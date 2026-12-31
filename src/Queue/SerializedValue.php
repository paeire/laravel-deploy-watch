<?php

namespace Paeire\LaravelDeployWatch\Queue;

final class SerializedValue
{
    public array $items = [];

    public function __construct(
        public readonly string $type,
        public readonly string|int|float|bool|null $value = null,
        public readonly ?string $class = null,
    ) {}

    public function property(string $name): ?self
    {
        foreach ($this->items as $key => $item) {
            if (self::plainName((string) $key) === $name) {
                return $item;
            }
        }

        return null;
    }

    public function text(): ?string
    {
        return $this->type === 'string' ? (string) $this->value : null;
    }

    public function hasValidNames(): bool
    {
        foreach (array_keys($this->items) as $key) {
            if (str_starts_with((string) $key, "\0") && preg_match('/^\0[^\0]+\0./s', (string) $key) !== 1) {
                return false;
            }
        }

        return true;
    }

    public static function plainName(string $key): string
    {
        $end = strrpos($key, "\0");

        return $end === false ? $key : substr($key, $end + 1);
    }
}
