<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Audit;

use Cake\Log\Log;
use Psr\Log\AbstractLogger;
use Stringable;
use Throwable;

/**
 * PSR-3 logger for audit lines under the `mcp_audit` scope.
 *
 * Mirrors the host-facing `mcp` logger pattern: forwards to Cake's `Log`
 * with the audit scope forced on, flattening context the way Cake engines
 * expect (exceptions appended, scalars as key=value pairs).
 */
final class AuditLogger extends AbstractLogger
{
    /**
     * Log scope for audit lines.
     */
    public const string SCOPE = 'mcp_audit';

    /**
     * @param mixed $level PSR-3 level
     * @param \Stringable|string $message Log message
     * @param array<string, mixed> $context Log context
     * @return void
     */
    public function log(mixed $level, Stringable|string $message, array $context = []): void
    {
        $context['scope'] = array_values(array_unique([...(array)($context['scope'] ?? []), self::SCOPE]));
        $message = (string)$message;

        $extra = [];

        foreach ($context as $key => $value) {
            if ($key === 'scope' || str_contains($message, '{' . $key . '}')) {
                continue;
            }

            if ($value instanceof Throwable) {
                $extra[] = "\n" . $value;
            } elseif (is_scalar($value) || $value instanceof Stringable) {
                $extra[] = ' ' . $key . '=' . $value;
            }
        }

        usort($extra, static fn(string $left, string $right): int => ($left[0] === "\n") <=> ($right[0] === "\n"));

        Log::write(is_string($level) ? $level : 'info', $message . implode('', $extra), $context);
    }
}
