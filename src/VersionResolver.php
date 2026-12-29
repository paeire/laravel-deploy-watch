<?php

namespace Paeire\LaravelDeployWatch;

use Paeire\LaravelDeployWatch\Contracts\ResolvesVersion;
use Paeire\LaravelDeployWatch\Support\Text;

class VersionResolver implements ResolvesVersion
{
    private const READ_LIMIT = 1024;

    public function __construct(
        private readonly ?string $version,
        private readonly ?string $file,
        private readonly string $basePath,
    ) {}

    public function resolve(): ?string
    {
        return Text::line($this->version)
            ?? $this->read($this->file ?? $this->basePath.'/REVISION')
            ?? $this->git()
            ?? $this->release();
    }

    private function git(): ?string
    {
        $directory = $this->basePath.'/.git';
        $head = $this->read($directory.'/HEAD') ?? '';

        if (! str_starts_with($head, 'ref: ')) {
            return $this->commit($head);
        }

        $reference = substr($head, 5);

        if (preg_match('#^refs/[^\\\\\s]+$#', $reference) !== 1 || str_contains($reference, '..')) {
            return null;
        }

        return $this->commit($this->read($directory.'/'.$reference) ?? '') ?? $this->packed($directory, $reference);
    }

    private function packed(string $directory, string $reference): ?string
    {
        $path = $directory.'/packed-refs';
        $file = is_file($path) && is_readable($path) ? fopen($path, 'r') : false;

        if ($file === false) {
            return null;
        }

        try {
            while (($line = fgets($file, self::READ_LIMIT)) !== false) {
                [$commit, $name] = [...explode(' ', rtrim($line), 2), ''];

                if ($name === $reference) {
                    return $this->commit($commit);
                }
            }
        } finally {
            fclose($file);
        }

        return null;
    }

    private function commit(string $value): ?string
    {
        return preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/D', $value) === 1 ? $value : null;
    }

    private function release(): ?string
    {
        $path = realpath($this->basePath) ?: $this->basePath;

        return basename(dirname($path)) === 'releases' ? Text::line(basename($path)) : null;
    }

    private function read(string $path): ?string
    {
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        return Text::line((string) file_get_contents($path, length: self::READ_LIMIT));
    }
}
