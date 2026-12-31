<?php

namespace Paeire\LaravelDeployWatch\Queue;

use PhpToken;
use ReflectionClass;

final class ConstructorAssignments
{
    public static function of(ReflectionClass $class): array
    {
        $constructor = $class->getConstructor();
        $file = $constructor?->getFileName();

        if (! $file || ! is_readable($file) || $constructor->getDeclaringClass()->getName() !== $class->getName()) {
            return [];
        }

        $length = $constructor->getEndLine() - $constructor->getStartLine() + 1;
        $lines = array_slice(file($file) ?: [], $constructor->getStartLine() - 1, $length);
        $tokens = array_values(array_filter(
            PhpToken::tokenize('<?php '.implode('', $lines)),
            fn (PhpToken $token) => ! $token->isIgnorable(),
        ));

        return self::assigned($tokens);
    }

    private static function assigned(array $tokens): array
    {
        $names = [];
        $depth = 0;
        $inside = false;

        foreach ($tokens as $index => $token) {
            $inside = $inside || $token->is('__construct');

            if (! $inside) {
                continue;
            }

            if ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($token->is('}')) {
                if (--$depth === 0) {
                    break;
                }
            }

            if ($depth === 1
                && $tokens[$index - 1]->is([';', '{', '}'])
                && $token->is('$this')
                && ($tokens[$index + 1] ?? null)?->is(T_OBJECT_OPERATOR)
                && ($tokens[$index + 2] ?? null)?->is(T_STRING)
                && ($tokens[$index + 3] ?? null)?->is('=')) {
                $names[] = $tokens[$index + 2]->text;
            }
        }

        return $names;
    }
}
