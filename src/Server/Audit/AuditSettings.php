<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Audit;

use Crustum\Mcp\Support\McpConfig;
use InvalidArgumentException;

/**
 * Per-server audit configuration.
 *
 * Constructed on the server class (`protected static ?AuditSettings $audit`),
 * merged over shared `Mcp.audit` knob defaults. There is no global on/off
 * switch: a null server value means no auditing for that server.
 */
final class AuditSettings
{
    /**
     * Methods eligible for auditing.
     *
     * @var list<string>
     */
    public const METHODS = ['tools/call', 'prompts/get', 'resources/read'];

    /**
     * @param list<string> $methods Audited JSON-RPC methods
     * @param bool|null $log Write one log line per call (shared default when null)
     * @param bool|null $arguments Record call arguments (shared default when null)
     * @param array<int, mixed> $redact Argument names redacted at any depth, merged over the shared list
     * @param int|null $maxLength Longest string value kept (shared default when null)
     */
    public function __construct(
        public readonly array $methods = ['tools/call'],
        public readonly ?bool $log = null,
        public readonly ?bool $arguments = null,
        public readonly array $redact = [],
        public readonly ?int $maxLength = null,
    ) {
        if ($this->methods === []) {
            throw new InvalidArgumentException('MCP audit methods must not be empty. Set the server audit to null to disable auditing.');
        }

        foreach ($this->methods as $method) {
            if (!in_array($method, self::METHODS, true)) {
                throw new InvalidArgumentException("Unknown MCP audit method [{$method}].");
            }
        }

        foreach ($this->redact as $name) {
            if (!is_string($name) || $name === '') {
                throw new InvalidArgumentException('MCP audit redact names must be non-empty strings.');
            }
        }

        if ($this->maxLength !== null && $this->maxLength < 0) {
            throw new InvalidArgumentException('MCP audit maxLength must be zero or greater.');
        }
    }

    /**
     * Resolve effective settings for a server.
     *
     * Null stays null (auditing off). Otherwise per-server values win and
     * null knobs inherit the shared `Mcp.audit` defaults.
     *
     * @param self|null $server Server-level settings
     * @return self|null
     */
    public static function resolve(?self $server): ?self
    {
        if (!$server instanceof AuditSettings) {
            return null;
        }

        return new self(
            methods: $server->methods,
            log: $server->log ?? self::sharedBool('log', true),
            arguments: $server->arguments ?? self::sharedBool('arguments', true),
            redact: array_values(array_unique([...self::sharedRedact(), ...$server->redact])),
            maxLength: $server->maxLength ?? self::sharedMaxLength(),
        );
    }

    /**
     * Build client-side settings from `withAudit()` overrides.
     *
     * @param array<string, mixed> $overrides Redact/log/arguments/maxLength/methods overrides
     * @return self
     */
    public static function forClient(array $overrides = []): self
    {
        $methods = $overrides['methods'] ?? self::METHODS;

        if (!is_array($methods)) {
            throw new InvalidArgumentException('MCP audit methods must be a list of method names.');
        }

        foreach (['log', 'arguments'] as $key) {
            if (array_key_exists($key, $overrides) && $overrides[$key] !== null && !is_bool($overrides[$key])) {
                throw new InvalidArgumentException("MCP audit setting [{$key}] must be a boolean.");
            }
        }

        if (array_key_exists('redact', $overrides) && !is_array($overrides['redact'])) {
            throw new InvalidArgumentException('MCP audit setting [redact] must be a list of argument names.');
        }

        if (array_key_exists('maxLength', $overrides) && $overrides['maxLength'] !== null && (!is_int($overrides['maxLength']) || $overrides['maxLength'] < 0)) {
            throw new InvalidArgumentException('MCP audit setting [maxLength] must be zero or greater.');
        }

        return self::resolve(new self(
            methods: array_values($methods),
            log: $overrides['log'] ?? null,
            arguments: $overrides['arguments'] ?? null,
            redact: $overrides['redact'] ?? [],
            maxLength: $overrides['maxLength'] ?? null,
        ));
    }

    /**
     * Read a shared boolean knob, failing closed on wrong types.
     *
     * @param string $key Setting key under `Mcp.audit`
     * @param bool $default Default value
     * @return bool
     */
    protected static function sharedBool(string $key, bool $default): bool
    {
        $value = McpConfig::read("audit.{$key}", $default);

        if (!is_bool($value)) {
            throw new InvalidArgumentException("MCP audit setting [{$key}] must be a boolean.");
        }

        return $value;
    }

    /**
     * Read the shared redact list, failing closed on wrong types.
     *
     * @return list<string>
     */
    protected static function sharedRedact(): array
    {
        $value = McpConfig::read('audit.redact', []);

        if (!is_array($value)) {
            throw new InvalidArgumentException('MCP audit setting [redact] must be a list of argument names.');
        }

        $filtered = array_values(array_filter(
            $value,
            static fn(mixed $name): bool => is_string($name) && $name !== '',
        ));

        if (count($filtered) !== count($value)) {
            throw new InvalidArgumentException('MCP audit setting [redact] must be a list of argument names.');
        }

        return $filtered;
    }

    /**
     * Read the shared max length, failing closed on wrong types.
     *
     * @return int
     */
    protected static function sharedMaxLength(): int
    {
        $value = McpConfig::read('audit.maxLength', 200);

        if (!is_int($value) || $value < 0) {
            throw new InvalidArgumentException('MCP audit setting [maxLength] must be zero or greater.');
        }

        return $value;
    }
}
