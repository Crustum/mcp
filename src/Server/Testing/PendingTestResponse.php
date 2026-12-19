<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Testing;

use Cake\Event\EventManager;
use Crustum\Mcp\Enums\MetaKey;
use Crustum\Mcp\Enums\ProtocolVersion;
use Crustum\Mcp\Event\McpRequestBuildingEvent;
use Crustum\Mcp\Exception\JsonRpcException;
use Crustum\Mcp\Server;
use Crustum\Mcp\Server\Contracts\HasUriTemplate;
use Crustum\Mcp\Server\McpRequestBuilder;
use Crustum\Mcp\Server\Primitive;
use Crustum\Mcp\Server\Prompt;
use Crustum\Mcp\Server\Resource;
use Crustum\Mcp\Server\Tool;
use Crustum\Mcp\Server\Transport\FakeTransporter;
use Crustum\Mcp\Support\ContainerRegistry;
use Crustum\Mcp\Support\UriTemplate;
use Crustum\Mcp\Transport\JsonRpcRequest;
use Crustum\Mcp\Transport\JsonRpcResponse;
use InvalidArgumentException;
use Stringable;

/**
 * Pending MCP server test response builder.
 */
class PendingTestResponse
{
    /**
     * Client capabilities advertised to handlers in test requests.
     *
     * @var array<string, mixed>
     */
    protected array $clientCapabilities = [];

    /**
     * @param class-string<\Crustum\Mcp\Server> $serverClass Server class name
     */
    public function __construct(
        protected string $serverClass,
        protected mixed $actingAs = null,
    ) {
    }

    /**
     * Act as an authenticated principal for the next test request.
     *
     * @param mixed $principal Authenticated principal
     * @return static
     */
    public function actingAs(mixed $principal): static
    {
        $clone = clone $this;
        $clone->actingAs = $principal;

        return $clone;
    }

    /**
     * Advertise client capabilities for the next test request.
     *
     * @param array<string, mixed> $capabilities Client capabilities
     * @return static
     */
    public function withClientCapabilities(array $capabilities): static
    {
        $clone = clone $this;
        $clone->clientCapabilities = $capabilities;

        return $clone;
    }

    /**
     * Execute a tools/call test request.
     *
     * @param \Crustum\Mcp\Server\Tool|class-string<\Crustum\Mcp\Server\Tool> $tool Tool instance or class name
     * @param array<string, mixed> $arguments Tool arguments
     * @return \Crustum\Mcp\Server\Testing\TestResponse
     */
    public function tool(Tool|string $tool, array $arguments = []): TestResponse
    {
        return $this->run('tools/call', $tool, $arguments);
    }

    /**
     * Execute a prompts/get test request.
     *
     * @param \Crustum\Mcp\Server\Prompt|class-string<\Crustum\Mcp\Server\Prompt> $prompt Prompt instance or class name
     * @param array<string, mixed> $arguments Prompt arguments
     * @return \Crustum\Mcp\Server\Testing\TestResponse
     */
    public function prompt(Prompt|string $prompt, array $arguments = []): TestResponse
    {
        return $this->run('prompts/get', $prompt, $arguments);
    }

    /**
     * Execute a resources/read test request.
     *
     * @param \Crustum\Mcp\Server\Resource|class-string<\Crustum\Mcp\Server\Resource> $resource Resource instance or class name
     * @param array<string, mixed> $arguments Resource arguments
     * @return \Crustum\Mcp\Server\Testing\TestResponse
     */
    public function resource(Resource|string $resource, array $arguments = []): TestResponse
    {
        return $this->run('resources/read', $resource, $arguments);
    }

    /**
     * Execute a completion/complete test request.
     *
     * @param \Crustum\Mcp\Server\Primitive|class-string<\Crustum\Mcp\Server\Primitive> $primitive Completable primitive
     * @param string $argumentName Argument name
     * @param string $argumentValue Partial argument value
     * @param array<string, mixed> $currentArgs Current argument values
     * @return \Crustum\Mcp\Server\Testing\TestResponse
     */
    public function completion(
        Primitive|string $primitive,
        string $argumentName,
        string $argumentValue = '',
        array $currentArgs = [],
    ): TestResponse {
        $primitive = $this->resolvePrimitive($primitive);
        $server = $this->initializeServer();

        $request = new JsonRpcRequest(
            uniqid(),
            'completion/complete',
            [
                'ref' => $this->buildCompletionRef($primitive),
                'argument' => [
                    'name' => $argumentName,
                    'value' => $argumentValue,
                ],
                'context' => [
                    'arguments' => $currentArgs,
                ],
                '_meta' => $this->meta(),
            ],
        );

        $response = $this->executeRequest($server, $request);

        return new TestResponse($primitive, $response, $this->actingAs, $server, $request);
    }

    /**
     * List all registered tools from the server.
     *
     * @return \Crustum\Mcp\Server\Testing\TestListResponse
     */
    public function tools(): TestListResponse
    {
        $server = $this->initializeServer();
        $tools = [];
        $cursor = null;

        do {
            $request = new JsonRpcRequest(
                uniqid(),
                'tools/list',
                $cursor !== null ? ['cursor' => $cursor] : [],
            );

            $response = $this->executeRequest($server, $request);

            if (!$response instanceof JsonRpcResponse) {
                throw new InvalidArgumentException('Expected a JsonRpcResponse for [tools/list].');
            }

            $result = $response->toArray()['result'] ?? null;

            if (!is_array($result) || !is_array($result['tools'] ?? null)) {
                throw new InvalidArgumentException('Invalid tools/list response from server.');
            }

            $tools = [...$tools, ...$result['tools']];
            $cursor = is_string($result['nextCursor'] ?? null) ? $result['nextCursor'] : null;
        } while ($cursor !== null);

        return new TestListResponse($tools);
    }

    /**
     * List all registered resources from the server.
     *
     * @return \Crustum\Mcp\Server\Testing\TestListResponse
     */
    public function resources(): TestListResponse
    {
        $server = $this->initializeServer();
        $resources = [];
        $cursor = null;

        do {
            $request = new JsonRpcRequest(
                uniqid(),
                'resources/list',
                $cursor !== null ? ['cursor' => $cursor] : [],
            );

            $response = $this->executeRequest($server, $request);

            if (!$response instanceof JsonRpcResponse) {
                throw new InvalidArgumentException('Expected a JsonRpcResponse for [resources/list].');
            }

            $result = $response->toArray()['result'] ?? null;

            if (!is_array($result) || !is_array($result['resources'] ?? null)) {
                throw new InvalidArgumentException('Invalid resources/list response from server.');
            }

            $resources = [...$resources, ...$result['resources']];
            $cursor = is_string($result['nextCursor'] ?? null) ? $result['nextCursor'] : null;
        } while ($cursor !== null);

        return new TestListResponse($resources);
    }

    /**
     * List all registered prompts from the server.
     *
     * @return \Crustum\Mcp\Server\Testing\TestListResponse
     */
    public function prompts(): TestListResponse
    {
        $server = $this->initializeServer();
        $prompts = [];
        $cursor = null;

        do {
            $request = new JsonRpcRequest(
                uniqid(),
                'prompts/list',
                $cursor !== null ? ['cursor' => $cursor] : [],
            );

            $response = $this->executeRequest($server, $request);

            if (!$response instanceof JsonRpcResponse) {
                throw new InvalidArgumentException('Expected a JsonRpcResponse for [prompts/list].');
            }

            $result = $response->toArray()['result'] ?? null;

            if (!is_array($result) || !is_array($result['prompts'] ?? null)) {
                throw new InvalidArgumentException('Invalid prompts/list response from server.');
            }

            $prompts = [...$prompts, ...$result['prompts']];
            $cursor = is_string($result['nextCursor'] ?? null) ? $result['nextCursor'] : null;
        } while ($cursor !== null);

        return new TestListResponse($prompts);
    }

    /**
     * Build a completion reference payload for a primitive.
     *
     * @param \Crustum\Mcp\Server\Primitive $primitive Primitive instance
     * @return array<string, mixed>
     */
    protected function buildCompletionRef(Primitive $primitive): array
    {
        return match (true) {
            $primitive instanceof Prompt => [
                'type' => 'ref/prompt',
                'name' => $primitive->name(),
            ],
            $primitive instanceof Resource => [
                'type' => 'ref/resource',
                'uri' => $primitive->uri(),
            ],
            default => throw new InvalidArgumentException('Unsupported primitive type for completion.'),
        };
    }

    /**
     * Resolve a primitive instance from a class name when needed.
     *
     * @param \Crustum\Mcp\Server\Primitive|class-string<\Crustum\Mcp\Server\Primitive> $primitive Primitive instance or class name
     * @return \Crustum\Mcp\Server\Primitive
     */
    protected function resolvePrimitive(Primitive|string $primitive): Primitive
    {
        if (!is_string($primitive)) {
            return $primitive;
        }

        $container = ContainerRegistry::getInstance();

        if ($container->has($primitive)) {
            return $container->get($primitive);
        }

        return new $primitive();
    }

    /**
     * Initialize the server under test.
     *
     * @return \Crustum\Mcp\Server
     */
    protected function initializeServer(): Server
    {
        $server = new ($this->serverClass)(new FakeTransporter());
        $server->start();

        return $server;
    }

    /**
     * Build the request meta advertised to handlers in test requests.
     *
     * @return array<string, mixed>
     */
    protected function meta(): array
    {
        return [
            MetaKey::PROTOCOL_VERSION->value => ProtocolVersion::LATEST->value,
            MetaKey::CLIENT_CAPABILITIES->value => $this->clientCapabilities,
        ];
    }

    /**
     * Execute a JSON-RPC request against the server under test.
     *
     * @param \Crustum\Mcp\Server $server Server instance
     * @param \Crustum\Mcp\Transport\JsonRpcRequest $request JSON-RPC request
     * @return \Crustum\Mcp\Transport\JsonRpcResponse|iterable<\Crustum\Mcp\Transport\JsonRpcResponse>
     */
    protected function executeRequest(Server $server, JsonRpcRequest $request): iterable|JsonRpcResponse
    {
        $listener = $this->registerIdentityListener();

        try {
            return (fn(): iterable|JsonRpcResponse => $this->runMethodHandle(
                $request,
                $this->createContext(),
            ))->call($server);
        } catch (JsonRpcException $jsonRpcException) {
            return $jsonRpcException->toJsonRpcResponse();
        } finally {
            $this->unregisterIdentityListener($listener);
            McpRequestBuilder::reset();
        }
    }

    /**
     * Register a one-shot listener that applies the test principal.
     *
     * @return callable(\Crustum\Mcp\Event\McpRequestBuildingEvent): void|null
     */
    protected function registerIdentityListener(): ?callable
    {
        if ($this->actingAs === null) {
            return null;
        }

        $principal = $this->actingAs;
        $listener = static function (McpRequestBuildingEvent $event) use ($principal): void {
            $event->getMcpRequest()->setIdentity($principal);
        };

        EventManager::instance()->on(McpRequestBuildingEvent::NAME, $listener);

        return $listener;
    }

    /**
     * Remove the test identity listener after a request.
     *
     * @param callable(\Crustum\Mcp\Event\McpRequestBuildingEvent): void|null $listener Registered listener
     * @return void
     */
    protected function unregisterIdentityListener(?callable $listener): void
    {
        if ($listener === null) {
            return;
        }

        EventManager::instance()->off(McpRequestBuildingEvent::NAME, $listener);
    }

    /**
     * Execute a JSON-RPC method test request for a primitive.
     *
     * @param string $method JSON-RPC method name
     * @param \Crustum\Mcp\Server\Primitive|class-string<\Crustum\Mcp\Server\Primitive> $primitive Primitive instance or class name
     * @param array<string, mixed> $arguments Request arguments
     * @return \Crustum\Mcp\Server\Testing\TestResponse
     */
    protected function run(string $method, Primitive|string $primitive, array $arguments = []): TestResponse
    {
        $primitive = $this->resolvePrimitive($primitive);
        $server = $this->initializeServer();

        $params = [
            ...$primitive->toMethodCall(),
            'arguments' => $arguments,
        ];

        if ($method === 'resources/read' && $primitive instanceof HasUriTemplate) {
            $params['uri'] = $this->expandUriTemplate($primitive->uriTemplate(), $arguments);
        }

        $id = uniqid();

        $params['_meta'] = [...$this->meta(), ...$params['_meta'] ?? [], 'progressToken' => $id];

        $request = new JsonRpcRequest($id, $method, $params);
        $response = $this->executeRequest($server, $request);

        return new TestResponse($primitive, $response, $this->actingAs, $server, $request);
    }

    /**
     * Expand a URI template using provided variables.
     *
     * @param \Crustum\Mcp\Support\UriTemplate $template URI template
     * @param array<string, mixed> $variables Template variables
     * @return string
     */
    protected function expandUriTemplate(UriTemplate $template, array $variables): string
    {
        $expanded = (string)$template;

        foreach ($template->variableNames() as $name) {
            if (!array_key_exists($name, $variables)) {
                throw new InvalidArgumentException("Missing value for URI template variable [{$name}].");
            }

            $value = $variables[$name];

            if (!is_scalar($value) && !$value instanceof Stringable) {
                throw new InvalidArgumentException("URI template variable [{$name}] must be a scalar or Stringable value.");
            }

            $value = (string)$value;

            if (str_contains($value, '/')) {
                throw new InvalidArgumentException("URI template variable [{$name}] value must not contain '/'.");
            }

            $expanded = str_replace('{' . $name . '}', $value, $expanded);
        }

        return $expanded;
    }
}
