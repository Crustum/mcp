<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Audit;

/**
 * Writes audit records to the log.
 */
final class AuditWriter
{
    /**
     * Log scope for audit lines.
     */
    public const string SCOPE = AuditLogger::SCOPE;

    /**
     * Write one audit line.
     *
     * @param array<string, mixed> $record Audit record
     * @return void
     */
    public function write(array $record): void
    {
        (new AuditLogger())->log($this->level($record), $this->line($record), []);
    }

    /**
     * Log level per outcome.
     *
     * @param array<string, mixed> $record Audit record
     * @return string
     */
    protected function level(array $record): string
    {
        return match ($record['outcome'] ?? null) {
            'ok' => 'info',
            'tool_error', 'invalid' => 'notice',
            default => 'warning',
        };
    }

    /**
     * Build the single-line audit record.
     *
     * @param array<string, mixed> $record Audit record
     * @return string
     */
    protected function line(array $record): string
    {
        $duration = $record['durationMs'] === null ? '-' : round($record['durationMs']) . 'ms';

        return sprintf(
            'MCP %s %s %s %s %s identity=%s client=%s session=%s request=%s args=%s',
            $record['direction'] ?? '-',
            $record['method'] ?? '-',
            $record['name'] ?? '-',
            $record['outcome'] ?? '-',
            $duration,
            $this->value($record['identity'] ?? null),
            $this->value($record['client'] ?? null),
            $this->value($record['session'] ?? null),
            $this->value($record['request'] ?? null),
            json_encode($record['arguments'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }

    /**
     * Render a scalar record value, dash for missing.
     *
     * @param mixed $value Record value
     * @return string
     */
    protected function value(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        if (is_scalar($value)) {
            return (string)$value;
        }

        return (string)json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
