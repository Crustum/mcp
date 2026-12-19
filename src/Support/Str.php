<?php
declare(strict_types=1);

namespace Crustum\Mcp\Support;

use Cake\Utility\Inflector;
use Stringable as PhpStringable;

/**
 * String helper utilities for MCP data accessors.
 */
class Str
{
    /**
     * Create a new stringable instance from a value.
     *
     * @param mixed $value Value to stringify
     * @return \Crustum\Mcp\Support\Stringable
     */
    public static function of(mixed $value): Stringable
    {
        if ($value === null) {
            return new Stringable('');
        }

        if (is_string($value)) {
            return new Stringable($value);
        }

        if (is_scalar($value) || $value instanceof PhpStringable) {
            return new Stringable((string)$value);
        }

        return new Stringable('');
    }

    /**
     * Convert a string to kebab-case.
     *
     * @param string $value Input string
     * @return string
     */
    public static function kebab(string $value): string
    {
        return Inflector::dasherize($value);
    }

    /**
     * Convert a string to headline case.
     *
     * @param string $value Input string
     * @return string
     */
    public static function headline(string $value): string
    {
        return ucwords(str_replace(['-', '_'], ' ', Inflector::dasherize($value)));
    }

    /**
     * Determine whether a value matches any of the given wildcard patterns.
     *
     * @param array<int, string>|string $patterns Wildcard patterns (`*` matches anything)
     * @param string $value Value to match
     * @param bool $ignoreCase Whether to match case-insensitively
     * @return bool
     */
    public static function is(array|string $patterns, string $value, bool $ignoreCase = false): bool
    {
        if ($ignoreCase) {
            $value = mb_strtolower($value);
        }

        foreach ((array)$patterns as $pattern) {
            if ($ignoreCase) {
                $pattern = mb_strtolower($pattern);
            }

            if ($pattern === $value) {
                return true;
            }

            if (str_contains($pattern, '*')) {
                $regex = '/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/s';

                if (preg_match($regex, $value) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Remove a single trailing suffix from a value.
     *
     * @param string $value Input string
     * @param string $suffix Suffix to remove once when present
     * @return string
     */
    public static function chopEnd(string $value, string $suffix): string
    {
        return $suffix !== '' && str_ends_with($value, $suffix)
            ? substr($value, 0, -strlen($suffix))
            : $value;
    }
}
