<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Methods;

use Cake\Validation\Validator;
use Crustum\Mcp\Enums\ErrorCode;
use Crustum\Mcp\Exception\JsonRpcException;
use Crustum\Mcp\Request;
use Crustum\Mcp\Response;
use Crustum\Mcp\ResponseFactory;
use Crustum\Mcp\Server\Audit\AuditRecorder;
use Crustum\Mcp\Server\Contracts\HasUriTemplate;
use Crustum\Mcp\Server\Contracts\Method;
use Crustum\Mcp\Server\McpRequestBuilder;
use Crustum\Mcp\Server\Methods\Trait\InteractsWithResponsesTrait;
use Crustum\Mcp\Server\Methods\Trait\ResolvesResourcesTrait;
use Crustum\Mcp\Server\Resource;
use Crustum\Mcp\Server\ResourceInvoker;
use Crustum\Mcp\Server\ServerContext;
use Crustum\Mcp\Transport\JsonRpcRequest;
use Crustum\Mcp\Transport\JsonRpcResponse;
use Generator;
use InvalidArgumentException;
use Throwable;

/**
 * MCP resources/read method handler.
 */
class ReadResource implements Method
{
    use InteractsWithResponsesTrait;
    use ResolvesResourcesTrait;

    /**
     * @inheritDoc
     */
    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $recorder = AuditRecorder::forHandler($context, 'resources/read', $request);
        $uri = $request->get('uri');
        $name = is_string($uri) && $uri !== '' ? $uri : '?';
        $recorded = false;

        try {
            $validator = new Validator();
            $validator
                ->add('uri', 'string', [
                    'rule' => is_string(...),
                    'message' => 'The uri field must be a string.',
                ])
                ->allowEmptyString('uri');

            $request->validate($validator);

            $uri = $request->get('uri');

            try {
                $resource = $this->resolveResource($uri, $context);
            } catch (InvalidArgumentException $invalidArgumentException) {
                throw new JsonRpcException(
                    $invalidArgumentException->getMessage(),
                    ErrorCode::INVALID_PARAMS->value,
                    $request->id,
                    is_string($uri) && $uri !== '' ? ['uri' => $uri] : null,
                );
            }

            $recorder = AuditRecorder::forPrimitive($recorder, $resource);

            $response = $this->callHandler(
                fn(): mixed => (new ResourceInvoker())->invoke($resource, $uri, $this->requestFor($request, $resource, $uri)),
                $request,
            );

            if (is_iterable($response)) {
                $recorded = true;

                return AuditRecorder::wrapStream($recorder, $name, [], $this->toJsonRpcStreamedResponse($request, $response, $this->serializable($resource, $uri)));
            }

            $result = $this->toJsonRpcResponse($request, $response, $this->serializable($resource, $uri));
            $recorder?->record($name, 'ok', []);
            $recorded = true;

            return $result;
        } catch (JsonRpcException $exception) {
            $recorder?->record(
                $name,
                $exception->getCode() === -32602 ? 'invalid' : 'error',
                [],
                $exception->getMessage(),
            );

            throw $exception;
        } catch (Throwable $throwable) {
            if (!$recorded) {
                $recorder?->record($name, 'error', [], $throwable->getMessage());
            }

            throw $throwable;
        }
    }

    /**
     * Build the handler request from the JSON-RPC message with URI context.
     *
     * @param \Crustum\Mcp\Transport\JsonRpcRequest $jsonRpcRequest JSON-RPC request
     * @param \Crustum\Mcp\Server\Resource $resource Resource instance
     * @param string $uri Resource URI
     * @return \Crustum\Mcp\Request
     */
    protected function requestFor(JsonRpcRequest $jsonRpcRequest, Resource $resource, string $uri): Request
    {
        $request = $jsonRpcRequest->toRequest();
        $request->setUri($uri);

        if ($resource instanceof HasUriTemplate) {
            $request->merge($resource->uriTemplate()->match($uri) ?? []);
        }

        return McpRequestBuilder::build($jsonRpcRequest, $request);
    }

    /**
     * Build the JSON-RPC serializer for resource responses.
     *
     * @param \Crustum\Mcp\Server\Resource $resource Resource instance
     * @param string $uri Resource URI
     * @return callable(\Crustum\Mcp\ResponseFactory): array<string, mixed>
     */
    protected function serializable(Resource $resource, string $uri): callable
    {
        return fn(ResponseFactory $factory): array => $factory->mergeMeta([
            'contents' => $factory->responses()
                ->map(fn(Response $response): array => (new ResourceInvoker())->contents($resource, $uri, $response))
                ->toList(),
        ]);
    }
}
