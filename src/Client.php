<?php
declare(strict_types=1);

namespace Crustum\Mcp;

use Cake\Collection\Collection;
use Cake\Core\Configure;
use Cake\Utility\Hash;
use Crustum\Mcp\Client\ClientManager;
use Crustum\Mcp\Client\Contracts\Transport;
use Crustum\Mcp\Client\Exception\AuthorizationRequiredException;
use Crustum\Mcp\Client\Methods\Ping;
use Crustum\Mcp\Client\Methods\Prompts\GetPrompt;
use Crustum\Mcp\Client\Methods\Prompts\ListPrompts;
use Crustum\Mcp\Client\Methods\Resources\ListResources;
use Crustum\Mcp\Client\Methods\Resources\ReadResource;
use Crustum\Mcp\Client\Methods\Tools\CallTool;
use Crustum\Mcp\Client\Methods\Tools\ListTools;
use Crustum\Mcp\Client\Primitives\Tool;
use Crustum\Mcp\Client\Protocol;
use Crustum\Mcp\Client\ResponseCache;
use Crustum\Mcp\Client\Schema\DiscoverResult;
use Crustum\Mcp\Client\Schema\InitializeResult;
use Crustum\Mcp\Client\Schema\PromptResult;
use Crustum\Mcp\Client\Schema\ResourceReadResult;
use Crustum\Mcp\Client\Schema\ToolResult;
use Crustum\Mcp\Client\Transport\HttpTransport;
use Crustum\Mcp\Client\Transport\StdioTransport;
use Crustum\Mcp\Client\Transport\TransportFactory;
use Crustum\Mcp\Enums\ErrorCode;
use Crustum\Mcp\Enums\ProtocolVersion;
use Crustum\Mcp\Exception\ClientException;
use Crustum\Mcp\Exception\JsonRpcException;
use Crustum\Mcp\Schema\Implementation;
use Crustum\Mcp\Server\Audit\AuditRecorder;
use Crustum\Mcp\Server\Audit\AuditSettings;
use Crustum\Mcp\Support\McpConfig;
use Crustum\Mcp\Support\MirroredParameters;
use Crustum\Mcp\Support\Str;
use Throwable;

/**
 * MCP client for local and remote servers.
 */
class Client
{
    /**
     * JSON-RPC protocol handler.
     *
     * @var \Crustum\Mcp\Client\Protocol
     */
    protected Protocol $protocol;

    /**
     * Registered client name for manager-backed unserialization.
     *
     * @var string|null
     */
    protected ?string $name = null;

    /**
     * Tool name patterns allowed on this client (null allows every tool).
     *
     * @var array<int, string>|null
     */
    protected ?array $onlyTools = null;

    /**
     * Tool name patterns blocked on this client.
     *
     * @var array<int, string>
     */
    protected array $exceptTools = [];

    /**
     * Outgoing call audit settings (null disables client-side auditing).
     *
     * @var \Crustum\Mcp\Server\Audit\AuditSettings|null
     */
    protected ?AuditSettings $audit = null;

    /**
     * Create a new MCP client.
     *
     * @param \Crustum\Mcp\Client\Contracts\Transport $transport Client transport
     * @param \Crustum\Mcp\Schema\Implementation|null $clientInfo Client implementation metadata
     */
    public function __construct(
        protected Transport $transport,
        public ?Implementation $clientInfo = null,
    ) {
        $this->clientInfo = $clientInfo ?? $this->defaultClientInfo();

        $this->protocol = new Protocol($this->transport, $this->clientInfo);
    }

    /**
     * Build default client implementation metadata.
     *
     * @return \Crustum\Mcp\Schema\Implementation
     */
    protected function defaultClientInfo(): Implementation
    {
        return new Implementation(
            name: (string)Configure::read('App.name', 'CakePHP MCP Client'),
            version: '0.0.1',
        );
    }

    /**
     * Set the registered client name.
     *
     * @param string|null $name Client name
     * @return static
     */
    public function setName(?string $name): static
    {
        $this->name = $name;

        return $this;
    }

    /**
     * Get the registered client name.
     *
     * @return string|null
     */
    public function getName(): ?string
    {
        return $this->name;
    }

    /**
     * Enable auditing for outgoing calls made through this client.
     *
     * @param array<string, mixed> $overrides Methods, log, arguments, redact and maxLength overrides
     * @return static
     */
    public function withAudit(array $overrides = []): static
    {
        $clone = clone $this;
        $clone->audit = AuditSettings::forClient($overrides);

        return $clone;
    }

    /**
     * Label identifying this client in audit records.
     *
     * @return string
     */
    public function auditLabel(): string
    {
        if ($this->name !== null && $this->name !== '') {
            return $this->name;
        }

        if ($this->transport instanceof HttpTransport) {
            return $this->transport->url();
        }

        return 'local';
    }

    /**
     * Resolve the client-side audit identity.
     *
     * @param string $method JSON-RPC method
     * @return mixed
     */
    protected function auditIdentity(string $method): mixed
    {
        $resolver = McpConfig::read('audit.client_identity');

        if (!is_callable($resolver)) {
            return null;
        }

        try {
            return $resolver($this->auditLabel(), $method);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Create a client backed by a local stdio subprocess.
     *
     * @param string $command Subprocess command
     * @param array<int, string> $args Subprocess arguments
     * @param array<string, string> $env Subprocess environment variables
     * @return self
     */
    public static function local(string $command, array $args = [], array $env = []): self
    {
        return new self(new StdioTransport($command, $args, $env));
    }

    /**
     * Create a client backed by a remote HTTP MCP server.
     *
     * @param string $url MCP server URL
     * @return \Crustum\Mcp\WebClient
     */
    public static function web(string $url): WebClient
    {
        return new WebClient(new HttpTransport($url));
    }

    /**
     * Configure the transport timeout.
     *
     * @param float $seconds Timeout in seconds
     * @return static
     */
    public function withTimeout(float $seconds): static
    {
        $this->transport->setTimeoutSeconds($seconds);

        return $this;
    }

    /**
     * Limit the client to tools matching the given name patterns.
     *
     * @param array<int, string> $tools Tool name patterns
     * @return static
     */
    public function onlyTools(array $tools): static
    {
        $this->onlyTools = $tools;

        return $this;
    }

    /**
     * Block tools matching the given name patterns on this client.
     *
     * @param array<int, string> $tools Tool name patterns
     * @return static
     */
    public function exceptTools(array $tools): static
    {
        $this->exceptTools = $tools;

        return $this;
    }

    /**
     * Determine whether a tool may be listed or called on this client.
     *
     * @param string $name Tool name
     * @return bool
     */
    public function allowsTool(string $name): bool
    {
        return ($this->onlyTools === null || Str::is($this->onlyTools, $name))
            && !Str::is($this->exceptTools, $name);
    }

    /**
     * Enable client-side response caching.
     *
     * @param string|null $store Cache engine name (null = default)
     * @param string|null $for Authorization context discriminator
     * @return static
     */
    public function withCache(?string $store = null, ?string $for = null): static
    {
        $this->protocol->useCache(new ResponseCache($store, $for));

        return $this;
    }

    /**
     * Disable client-side response caching.
     *
     * @return static
     */
    public function withoutCache(): static
    {
        $this->protocol->useCache(null);

        return $this;
    }

    /**
     * Connect and initialize the MCP session.
     *
     * @return static
     */
    public function connect(): static
    {
        $this->protocol->connect();

        return $this;
    }

    /**
     * Disconnect from the MCP server.
     *
     * @return void
     */
    public function disconnect(): void
    {
        $this->protocol->disconnect();
    }

    /**
     * Determine whether the client is connected.
     *
     * @return bool
     */
    public function connected(): bool
    {
        return $this->protocol->connected();
    }

    /**
     * Get the initialize handshake result.
     *
     * @return \Crustum\Mcp\Client\Schema\InitializeResult|null
     */
    public function initializeResult(): ?InitializeResult
    {
        return $this->protocol->initializeResult();
    }

    /**
     * Get the discover handshake result.
     *
     * @return \Crustum\Mcp\Client\Schema\DiscoverResult|null
     */
    public function discoverResult(): ?DiscoverResult
    {
        return $this->protocol->discoverResult();
    }

    /**
     * Get the negotiated server capabilities.
     *
     * @return array<string, mixed>
     */
    public function capabilities(): array
    {
        $this->protocol->connect();

        return $this->protocol->capabilities();
    }

    /**
     * Get the negotiated server implementation.
     *
     * @return \Crustum\Mcp\Schema\Implementation|null
     */
    public function serverInfo(): ?Implementation
    {
        $this->protocol->connect();

        return $this->protocol->serverInfo();
    }

    /**
     * Get the negotiated server instructions.
     *
     * @return string|null
     */
    public function instructions(): ?string
    {
        $this->protocol->connect();

        return $this->protocol->instructions();
    }

    /**
     * Pin the protocol version used by the client.
     *
     * @param \Crustum\Mcp\Enums\ProtocolVersion|null $version Protocol version to pin
     * @return static
     */
    public function withProtocolVersion(?ProtocolVersion $version): static
    {
        if ($version instanceof ProtocolVersion && !in_array($version->value, ProtocolVersion::clientSupported(), true)) {
            throw new ClientException(sprintf(
                'This client does not support protocol version [%s]. It supports [%s].',
                $version->value,
                implode(', ', ProtocolVersion::clientSupported()),
            ));
        }

        $this->protocol->pinProtocolVersion($version);

        return $this;
    }

    /**
     * Get the negotiated protocol version.
     *
     * @return \Crustum\Mcp\Enums\ProtocolVersion
     */
    public function protocolVersion(): ProtocolVersion
    {
        $this->protocol->connect();

        return $this->protocol->connectionProtocol();
    }

    /**
     * Ping the MCP server.
     *
     * @return void
     */
    public function ping(): void
    {
        (new Ping())->handle($this->protocol);
    }

    /**
     * List available tools from the MCP server.
     *
     * @param int|null $limit Maximum number of tools to fetch
     * @param iterable<string, \Crustum\Mcp\Client\Primitives\Tool>|null $default Fallback tools when authorization is required
     * @return \Cake\Collection\Collection<string, \Crustum\Mcp\Client\Primitives\Tool>
     */
    public function tools(?int $limit = null, ?iterable $default = null): Collection
    {
        try {
            $tools = (new ListTools(client: $this, limit: $limit))->handle($this->protocol)
                ->filter(fn(Tool $tool): bool => $this->allowsTool($tool->name))
                ->toArray();

            return new Collection($tools);
        } catch (AuthorizationRequiredException $authorizationRequiredException) {
            if ($default === null) {
                throw $authorizationRequiredException;
            }

            return new Collection($default);
        }
    }

    /**
     * Call a tool on the MCP server.
     *
     * @param \Crustum\Mcp\Client\Primitives\Tool|string $tool Tool primitive or name
     * @param array<string, mixed> $arguments Tool arguments
     * @return \Crustum\Mcp\Client\Schema\ToolResult
     */
    public function callTool(Tool|string $tool, array $arguments = []): ToolResult
    {
        $name = $tool instanceof Tool ? $tool->name : $tool;
        $mirroredParameters = $tool instanceof Tool ? $tool->mirroredParameters() : null;

        if (!$this->allowsTool($name)) {
            throw new ClientException("MCP tool [{$name}] is not allowed on this client.");
        }

        $recorder = AuditRecorder::forMethod($this->audit, 'out', 'tools/call', $this->auditIdentity('tools/call'), null, null, $this->auditLabel());

        try {
            try {
                $result = (new CallTool($name, $arguments, $mirroredParameters))->handle($this->protocol);
            } catch (JsonRpcException $jsonRpcException) {
                if ($jsonRpcException->getCode() !== ErrorCode::HEADER_MISMATCH->value) {
                    throw $jsonRpcException;
                }

                $refreshedTools = $this->tools()->toArray();
                $refreshed = ($refreshedTools[$name] ?? null)?->mirroredParameters();

                if (
                    !$refreshed instanceof MirroredParameters
                    || $refreshed->headers($arguments) === ($mirroredParameters?->headers($arguments) ?? [])
                ) {
                    throw $jsonRpcException;
                }

                $result = (new CallTool($name, $arguments, $refreshed))->handle($this->protocol);
            }

            $recorder?->record($name, $result->isError ? 'tool_error' : 'ok', $arguments, $result->isError ? $result->text() : null);

            return $result;
        } catch (AuthorizationRequiredException $exception) {
            $recorder?->record($name, 'unauthorized', $arguments, $exception->getMessage());

            throw $exception;
        } catch (Throwable $throwable) {
            $recorder?->record($name, 'error', $arguments, $throwable->getMessage());

            throw $throwable;
        }
    }

    /**
     * List available prompts from the MCP server.
     *
     * @param int|null $limit Maximum number of prompts to fetch
     * @param iterable<string, \Crustum\Mcp\Client\Primitives\Prompt>|null $default Fallback prompts when authorization is required
     * @return \Cake\Collection\Collection<string, \Crustum\Mcp\Client\Primitives\Prompt>
     */
    public function prompts(?int $limit = null, ?iterable $default = null): Collection
    {
        try {
            return (new ListPrompts(limit: $limit))->handle($this->protocol);
        } catch (AuthorizationRequiredException $authorizationRequiredException) {
            if ($default === null) {
                throw $authorizationRequiredException;
            }

            return new Collection($default);
        }
    }

    /**
     * Get a prompt from the MCP server.
     *
     * @param string $name Prompt name
     * @param array<string, mixed> $arguments Prompt arguments
     * @return \Crustum\Mcp\Client\Schema\PromptResult
     */
    public function getPrompt(string $name, array $arguments = []): PromptResult
    {
        $recorder = AuditRecorder::forMethod($this->audit, 'out', 'prompts/get', $this->auditIdentity('prompts/get'), null, null, $this->auditLabel());

        try {
            $result = (new GetPrompt($name, $arguments))->handle($this->protocol);
            $recorder?->record($name, 'ok', $arguments);

            return $result;
        } catch (AuthorizationRequiredException $exception) {
            $recorder?->record($name, 'unauthorized', $arguments, $exception->getMessage());

            throw $exception;
        } catch (Throwable $throwable) {
            $recorder?->record($name, 'error', $arguments, $throwable->getMessage());

            throw $throwable;
        }
    }

    /**
     * List available resources from the MCP server.
     *
     * @param int|null $limit Maximum number of resources to fetch
     * @param iterable<string, \Crustum\Mcp\Client\Primitives\Resource>|null $default Fallback resources when authorization is required
     * @return \Cake\Collection\Collection<string, \Crustum\Mcp\Client\Primitives\Resource>
     */
    public function resources(?int $limit = null, ?iterable $default = null): Collection
    {
        try {
            return (new ListResources(limit: $limit))->handle($this->protocol);
        } catch (AuthorizationRequiredException $authorizationRequiredException) {
            if ($default === null) {
                throw $authorizationRequiredException;
            }

            return new Collection($default);
        }
    }

    /**
     * Read a resource from the MCP server.
     *
     * @param string $uri Resource URI
     * @return \Crustum\Mcp\Client\Schema\ResourceReadResult
     */
    public function readResource(string $uri): ResourceReadResult
    {
        $recorder = AuditRecorder::forMethod($this->audit, 'out', 'resources/read', $this->auditIdentity('resources/read'), null, null, $this->auditLabel());

        try {
            $result = (new ReadResource($uri))->handle($this->protocol);
            $recorder?->record($uri, 'ok', []);

            return $result;
        } catch (AuthorizationRequiredException $exception) {
            $recorder?->record($uri, 'unauthorized', [], $exception->getMessage());

            throw $exception;
        } catch (Throwable $throwable) {
            $recorder?->record($uri, 'error', [], $throwable->getMessage());

            throw $throwable;
        }
    }

    /**
     * Serialize the client for storage.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        if ($this->name !== null) {
            return ['name' => $this->name, 'audit' => $this->audit];
        }

        return [
            'name' => null,
            'clientInfo' => $this->clientInfo,
            'transport' => $this->transport->recipe(),
            'protocolVersion' => $this->protocol->pinnedProtocolVersion()?->value,
            'cache' => $this->protocol->cache(),
            'onlyTools' => $this->onlyTools,
            'exceptTools' => $this->exceptTools,
            'audit' => $this->audit,
        ];
    }

    /**
     * Restore a serialized client instance.
     *
     * @param array<string, mixed> $data Serialized client data
     * @return void
     */
    public function __unserialize(array $data): void
    {
        $this->name = Hash::get($data, 'name');

        if ($this->name !== null) {
            $resolved = ClientManager::getInstance()->build($this->name);

            $this->transport = $resolved->transport;
            $this->clientInfo = $resolved->clientInfo;
            $pinned = $resolved->protocol->pinnedProtocolVersion();
            $cache = $resolved->protocol->cache();
            $this->onlyTools = $resolved->onlyTools;
            $this->exceptTools = $resolved->exceptTools;
        } else {
            $this->clientInfo = Hash::get($data, 'clientInfo');
            $this->transport = TransportFactory::fromRecipe(Hash::get($data, 'transport'));
            $pinned = ProtocolVersion::tryFrom((string)Hash::get($data, 'protocolVersion'));
            $cache = Hash::get($data, 'cache');
            $this->onlyTools = Hash::get($data, 'onlyTools');
            $this->exceptTools = Hash::get($data, 'exceptTools', []);
        }

        $this->clientInfo ??= $this->defaultClientInfo();

        $audit = Hash::get($data, 'audit');
        $this->audit = $audit instanceof AuditSettings ? $audit : null;

        $this->protocol = new Protocol($this->transport, $this->clientInfo, $pinned);
        $this->protocol->useCache($cache instanceof ResponseCache ? $cache : null);
    }

    /**
     * Disconnect when the client instance is destroyed.
     */
    public function __destruct()
    {
        if ($this->connected()) {
            $this->disconnect();
        }
    }
}
