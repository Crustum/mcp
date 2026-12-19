<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Audit;

use Cake\Event\Event;
use Cake\Event\EventManager;
use Crustum\Mcp\Server\Attributes\AuditLog;
use Crustum\Mcp\Server\Authorization\ToolGate;
use Crustum\Mcp\Server\ServerContext;
use Crustum\Mcp\Support\OAuthDebugLog;
use Crustum\Mcp\Transport\JsonRpcRequest;
use Crustum\Mcp\Transport\JsonRpcResponse;
use Generator;
use Throwable;

/**
 * Records one MCP call: dispatches the audit event, then writes the log line.
 *
 * A throwing event listener never breaks the call: the failure is logged
 * under `mcp` and the call goes on.
 */
final class AuditRecorder
{
    /**
     * Event name dispatched per audited call, record array as event data.
     */
    public const string EVENT_NAME = 'Mcp.audit';

    /**
     * @var float
     */
    private float $startedAt;

    /**
     * @param \Crustum\Mcp\Server\Audit\AuditSettings $settings Effective settings
     * @param string $direction `in` (server) or `out` (client)
     * @param string $method JSON-RPC method
     * @param mixed $identity Caller identity or null
     * @param mixed $requestId JSON-RPC request id or null
     * @param string|null $session Session id or null
     * @param string|null $client OAuth client id (server) or named client / URL (client)
     */
    private function __construct(
        private readonly AuditSettings $settings,
        private readonly string $direction,
        private readonly string $method,
        private readonly mixed $identity,
        private readonly mixed $requestId,
        private readonly ?string $session = null,
        private readonly ?string $client = null,
    ) {
        $this->startedAt = microtime(true);
    }

    /**
     * Start recording a call, or null when it must not be recorded.
     *
     * @param \Crustum\Mcp\Server\Audit\AuditSettings|null $settings Effective settings
     * @param string $direction `in` (server) or `out` (client)
     * @param string $method JSON-RPC method
     * @param mixed $identity Caller identity or null
     * @param mixed $requestId JSON-RPC request id or null
     * @param string|null $session Session id or null
     * @param string|null $client OAuth client id (server) or named client / URL (client)
     * @return self|null
     */
    public static function forMethod(
        ?AuditSettings $settings,
        string $direction,
        string $method,
        mixed $identity,
        mixed $requestId,
        ?string $session = null,
        ?string $client = null,
    ): ?self {
        if (!$settings instanceof AuditSettings || !in_array($method, $settings->methods, true)) {
            return null;
        }

        return new self($settings, $direction, $method, $identity, $requestId, $session, $client);
    }

    /**
     * Start recording a method handler dispatch, or null when it must not be recorded.
     *
     * Identity comes from the container-bound MCP request (the same identity
     * tools read), never from the HTTP request directly.
     *
     * @param \Crustum\Mcp\Server\ServerContext $context Server runtime context
     * @param string $method JSON-RPC method
     * @param \Crustum\Mcp\Transport\JsonRpcRequest $request JSON-RPC request
     * @return self|null
     */
    public static function forHandler(ServerContext $context, string $method, JsonRpcRequest $request): ?self
    {
        return self::forMethod($context->audit, 'in', $method, self::containerIdentity(), $request->id);
    }

    /**
     * Read the identity from the container-bound MCP request.
     *
     * Shared with the tool gate so both see the same caller.
     *
     * @return mixed
     */
    public static function containerIdentity(): mixed
    {
        return ToolGate::containerIdentity();
    }

    /**
     * Apply a primitive-level audit attribute to a recorder.
     *
     * Disabled primitives drop the recorder; extra redact names merge in.
     *
     * @param self|null $recorder Recorder
     * @param object $primitive Tool, prompt, or resource instance
     * @return self|null
     */
    public static function forPrimitive(?self $recorder, object $primitive): ?self
    {
        $attribute = AuditLog::for($primitive);

        if (!$attribute instanceof AuditLog) {
            return $recorder;
        }

        if (!$attribute->enabled) {
            return null;
        }

        return $recorder?->withRedact($attribute->redact);
    }

    /**
     * Return a recorder with extra redacted names merged in.
     *
     * @param list<string> $extra Extra argument names to redact
     * @return self
     */
    public function withRedact(array $extra): self
    {
        $settings = new AuditSettings(
            methods: $this->settings->methods,
            log: $this->settings->log,
            arguments: $this->settings->arguments,
            redact: array_values(array_unique([...$this->settings->redact, ...$extra])),
            maxLength: $this->settings->maxLength,
        );

        return new self($settings, $this->direction, $this->method, $this->identity, $this->requestId, $this->session, $this->client);
    }

    /**
     * Extract the first text content from a result content list.
     *
     * @param mixed $content Result `content` list
     * @return string|null
     */
    public static function firstText(mixed $content): ?string
    {
        if (!is_array($content)) {
            return null;
        }

        foreach ($content as $item) {
            if (is_array($item) && ($item['type'] ?? null) === 'text' && isset($item['text']) && is_string($item['text'])) {
                return $item['text'];
            }
        }

        return null;
    }

    /**
     * Record one finished call.
     *
     * @param string $name Tool / prompt name or resource URI
     * @param string $outcome Outcome name
     * @param array<string, mixed> $arguments Call arguments
     * @param string|null $error Error message for non-ok outcomes
     * @return void
     */
    public function record(string $name, string $outcome, array $arguments = [], ?string $error = null): void
    {
        $this->write($name, $outcome, $arguments, $error, (microtime(true) - $this->startedAt) * 1000);
    }

    /**
     * Stream handler responses while recording the call on completion.
     *
     * The outcome comes from the final result frame (`isError` when present),
     * so streamed calls are audited as precisely as buffered ones. A handler
     * that throws mid-stream records `error`.
     *
     * @param self|null $recorder Recorder
     * @param string $name Tool / prompt name or resource URI
     * @param array<string, mixed> $arguments Call arguments
     * @param iterable<int, mixed> $responses Streamed responses
     * @return \Generator<int, \Crustum\Mcp\Transport\JsonRpcResponse>
     */
    public static function wrapStream(?self $recorder, string $name, array $arguments, iterable $responses): Generator
    {
        $outcome = 'ok';
        $error = null;

        try {
            foreach ($responses as $message) {
                $result = $message instanceof JsonRpcResponse ? $message->toArray()['result'] ?? null : null;

                if (is_array($result) && ($result['isError'] ?? false) === true) {
                    $outcome = 'tool_error';
                    $error = self::firstText($result['content'] ?? null);
                }

                yield $message;
            }
        } catch (Throwable $throwable) {
            $recorder?->record($name, 'error', $arguments, $throwable->getMessage());

            throw $throwable;
        }

        $recorder?->record($name, $outcome, $arguments, $error);
    }

    /**
     * Build the record, dispatch the event, write the log line.
     *
     * @param string $name Tool / prompt name or resource URI
     * @param string $outcome Outcome name
     * @param array<string, mixed> $arguments Call arguments
     * @param string|null $error Error message for non-ok outcomes
     * @param float|null $durationMs Call duration in milliseconds
     * @return void
     */
    protected function write(string $name, string $outcome, array $arguments, ?string $error, ?float $durationMs): void
    {
        $record = [
            'method' => $this->method,
            'direction' => $this->direction,
            'name' => mb_substr($name, 0, 255),
            'outcome' => $outcome,
            'identity' => $this->identity === null ? null : (string)$this->identity,
            'client' => $this->client,
            'session' => $this->session,
            'request' => $this->requestId === null ? null : mb_substr((string)$this->requestId, 0, 255),
            'arguments' => $this->recordArguments($arguments),
            'error' => $error === null ? null : mb_substr($error, 0, 255),
            'durationMs' => $durationMs,
        ];

        try {
            EventManager::instance()->dispatch(new Event(self::EVENT_NAME, null, $record));
        } catch (Throwable $throwable) {
            OAuthDebugLog::error(sprintf('MCP audit listener failed: %s', $throwable->getMessage()));
        }

        if ($this->settings->log) {
            (new AuditWriter())->write($record);
        }
    }

    /**
     * Redact and cap call arguments for the record.
     *
     * @param array<string, mixed> $arguments Call arguments
     * @return array<string, mixed>
     */
    protected function recordArguments(array $arguments): array
    {
        if (!$this->settings->arguments) {
            return [];
        }

        $redacted = $this->redact($arguments);

        if (strlen((string)json_encode($redacted)) > 2048) {
            return ['truncated' => true];
        }

        return $redacted;
    }

    /**
     * Redact sensitive argument names at any depth, then cut long strings.
     *
     * @param mixed $value Argument value
     * @param string|null $key Argument name at this level
     * @return mixed
     */
    protected function redact(mixed $value, ?string $key = null): mixed
    {
        if ($key !== null) {
            foreach ($this->settings->redact as $name) {
                if (strcasecmp($key, $name) === 0) {
                    return '[redacted]';
                }
            }
        }

        if (is_string($value)) {
            $maxLength = $this->settings->maxLength;

            return mb_strlen($value) > $maxLength ? mb_substr($value, 0, $maxLength) . '...' : $value;
        }

        if (is_array($value)) {
            $redacted = [];

            foreach ($value as $childKey => $child) {
                $redacted[$childKey] = $this->redact($child, is_string($childKey) ? $childKey : null);
            }

            return $redacted;
        }

        return $value;
    }
}
