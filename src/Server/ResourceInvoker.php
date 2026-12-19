<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server;

use Crustum\Mcp\Request;
use Crustum\Mcp\Response;
use Crustum\Mcp\Server\Contracts\HasUriTemplate;
use Crustum\Mcp\Server\Methods\Trait\InteractsWithResponsesTrait;
use Crustum\Mcp\Support\ContainerRegistry;
use Crustum\Mcp\Support\McpContainerBindings;
use Crustum\Mcp\Support\McpSdk;
use InvalidArgumentException;
use Traversable;

/**
 * Invoke MCP resource handlers outside the resources/read method.
 */
class ResourceInvoker
{
    use InteractsWithResponsesTrait;

    /**
     * Invoke a resource handler with URI context.
     *
     * The base request carries the RPC arguments, metadata, and identity for
     * normal `resources/read` calls. Embedded reads pass no base request, so
     * the handler is isolated from the calling request arguments while keeping
     * its metadata and identity.
     *
     * @param \Crustum\Mcp\Server\Resource $resource Resource instance
     * @param string $uri Resource URI
     * @param \Crustum\Mcp\Request|null $request Base request, if available
     * @return mixed
     */
    public function invoke(Resource $resource, string $uri, ?Request $request = null): mixed
    {
        $container = ContainerRegistry::getInstance();
        $current = $container->has(McpContainerBindings::REQUEST) ? $container->get(McpContainerBindings::REQUEST) : null;
        $request ??= new Request([], $current instanceof Request ? $current->meta() : null);
        $request->setUri($uri);

        if ($current instanceof Request && $request->getIdentity() === null) {
            $request->setIdentity($current->getIdentity());
        }

        if ($resource instanceof HasUriTemplate) {
            $variables = $resource->uriTemplate()->match($uri) ?? [];
            $request->merge($variables);
        }

        McpContainerBindings::bindRequest($container, $request);

        if ($resource instanceof AppResource) {
            McpContainerBindings::bind($container, McpContainerBindings::SDK, McpSdk::contents());
            McpContainerBindings::bind($container, McpContainerBindings::LIBRARY_SCRIPTS, $resource->libraryScripts());
        }

        try {
            $invoker = $container->get(ContainerInvoker::class);

            return $invoker->call([$resource, 'handle']);
        } finally {
            McpContainerBindings::releaseRequest($container);
            McpContainerBindings::release(
                $container,
                McpContainerBindings::SDK,
                McpContainerBindings::LIBRARY_SCRIPTS,
            );
            if ($current instanceof Request) {
                McpContainerBindings::bindRequest($container, $current);
            }
        }
    }

    /**
     * Read a single embedded resource response.
     *
     * @param \Crustum\Mcp\Server\Resource $resource Resource instance
     * @param string $uri Resource URI
     * @return \Crustum\Mcp\Response
     */
    public function read(Resource $resource, string $uri): Response
    {
        $container = ContainerRegistry::getInstance();
        $parent = $container->has(McpContainerBindings::REQUEST) ? $container->get(McpContainerBindings::REQUEST) : null;

        $child = new Request([], $parent instanceof Request ? $parent->meta() : null);

        if ($parent instanceof Request) {
            $child->setIdentity($parent->getIdentity());
        }

        McpContainerBindings::bindRequest($container, $child);

        try {
            $result = $this->invoke($resource, $uri);

            if ($result instanceof Traversable) {
                $result = iterator_to_array($result, false);
            }

            /** @var list<\Crustum\Mcp\Response> $responses */
            $responses = $this->toResponseFactory($result)->responses()
                ->reject(fn(Response $response): bool => $response->isNotification())
                ->toList();
        } finally {
            McpContainerBindings::releaseRequest($container);
            if ($parent instanceof Request) {
                McpContainerBindings::bindRequest($container, $parent);
            }
        }

        $error = null;

        foreach ($responses as $response) {
            if ($response->isError()) {
                $error = $response;
                break;
            }
        }

        if ($error instanceof Response) {
            return $error;
        }

        if (count($responses) !== 1) {
            throw new InvalidArgumentException('Resource [' . $uri . '] must return exactly one content item to be embedded, but returned ' . count($responses) . '.');
        }

        return $responses[0];
    }

    /**
     * Build the embedded contents array for a resource response.
     *
     * @param \Crustum\Mcp\Server\Resource $resource Resource instance
     * @param string $uri Resource URI
     * @param \Crustum\Mcp\Response $response Resource response
     * @return array<string, mixed>
     */
    public function contents(Resource $resource, string $uri, Response $response): array
    {
        $content = [
            ...$response->content()->toResource($resource),
            'uri' => $uri,
        ];

        $appMeta = $resource instanceof AppResource ? $resource->resolvedAppMeta() : null;

        if ($appMeta !== null && $appMeta !== []) {
            $content['_meta'] = array_merge($content['_meta'] ?? [], [
                'ui' => $appMeta,
            ]);
        }

        return $content;
    }
}
