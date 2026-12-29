<?php

namespace Paeire\LaravelDeployWatch\Console;

use Paeire\LaravelDeployWatch\Support\Text;
use PDOException;
use Throwable;

trait ExplainsFailures
{
    private function explain(Throwable $exception): string
    {
        if ($this->getOutput()->isVerbose()) {
            return $exception->getMessage();
        }

        $code = $exception instanceof PDOException ? (string) $exception->getCode() : '';

        return class_basename($exception).($code === '' ? '' : " [{$code}]").'. Run the command with -v to see the details.';
    }

    private function say(string $style, string $message): void
    {
        $this->components->{$style}(Text::escape($message));
    }
}
