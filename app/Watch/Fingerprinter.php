<?php

namespace App\Watch;

class Fingerprinter
{
    /**
     * Build a deterministic fingerprint for an exception payload so that
     * occurrences sharing class + location collapse into a single ErrorGroup.
     *
     * Laravel throws the failure of every scheduled command from the same line,
     * so those are also told apart by the command that failed.
     *
     * @param  array<string, mixed>  $exception
     */
    public function forException(array $exception): string
    {
        $class = $exception['class'] ?? $exception['exception_class'] ?? 'UnknownException';
        $file = $exception['file'] ?? $this->firstFrameValue($exception, 'file') ?? '';
        $line = $exception['line'] ?? $this->firstFrameValue($exception, 'line') ?? '';

        $parts = [$class, $file, $line];
        $scheduledCommand = $this->failedScheduledCommand($exception['message'] ?? null);

        if ($scheduledCommand !== null) {
            $parts[] = $scheduledCommand;
        }

        return hash('sha256', implode('|', array_map(fn (mixed $part): string => is_scalar($part) ? (string) $part : '', $parts)));
    }

    private function failedScheduledCommand(mixed $message): ?string
    {
        return is_string($message) && preg_match('/^Scheduled command \[(.+)\] failed with exit code \[/s', $message, $matches) === 1
            ? $matches[1]
            : null;
    }

    /**
     * @param  array<string, mixed>  $exception
     */
    private function firstFrameValue(array $exception, string $key): ?string
    {
        $stack = $exception['stacktrace'] ?? $exception['trace'] ?? [];

        if (! is_array($stack) || $stack === []) {
            return null;
        }

        $first = $stack[0] ?? null;

        return is_array($first) && is_scalar($first[$key] ?? null) ? (string) $first[$key] : null;
    }
}
