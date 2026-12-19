<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Methods;

use Cake\Collection\Collection;
use Cake\Validation\Validator;
use Crustum\Mcp\Exception\JsonRpcException;
use Crustum\Mcp\Response;
use Crustum\Mcp\ResponseFactory;
use Crustum\Mcp\Server\Audit\AuditRecorder;
use Crustum\Mcp\Server\ContainerInvoker;
use Crustum\Mcp\Server\Contracts\Method;
use Crustum\Mcp\Server\McpRequestBuilder;
use Crustum\Mcp\Server\Methods\Trait\InteractsWithResponsesTrait;
use Crustum\Mcp\Server\Methods\Trait\ResolvesPromptsTrait;
use Crustum\Mcp\Server\Prompt;
use Crustum\Mcp\Server\Prompts\Argument;
use Crustum\Mcp\Server\ServerContext;
use Crustum\Mcp\Support\ContainerRegistry;
use Crustum\Mcp\Support\McpContainerBindings;
use Crustum\Mcp\Transport\JsonRpcRequest;
use Crustum\Mcp\Transport\JsonRpcResponse;
use Generator;
use InvalidArgumentException;
use Throwable;

/**
 * MCP prompts/get method handler.
 */
class GetPrompt implements Method
{
    use InteractsWithResponsesTrait;
    use ResolvesPromptsTrait;

    /**
     * @inheritDoc
     */
    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $recorder = AuditRecorder::forHandler($context, 'prompts/get', $request);
        $arguments = $request->get('arguments');
        $arguments = is_array($arguments) ? $arguments : [];

        $name = $request->get('name');
        $name = is_string($name) && $name !== '' ? $name : '?';

        $recorded = false;

        try {
            $validator = new Validator();
            $validator
                ->add('name', 'string', [
                    'rule' => is_string(...),
                    'message' => 'The name field must be a string.',
                ])
                ->allowEmptyString('name');

            $request->validate($validator);

            try {
                $prompt = $this->resolvePrompt($request->get('name'), $context);
            } catch (InvalidArgumentException $invalidArgumentException) {
                throw new JsonRpcException($invalidArgumentException->getMessage(), -32602, $request->id);
            }

            $recorder = AuditRecorder::forPrimitive($recorder, $prompt);

            $this->validateRequiredArguments($prompt, $request);

            $response = $this->callHandler(
                function () use ($prompt, $request): mixed {
                    $container = ContainerRegistry::getInstance();
                    $mcpRequest = McpRequestBuilder::build($request);
                    McpContainerBindings::bindRequest($container, $mcpRequest);

                    try {
                        $invoker = $container->get(ContainerInvoker::class);

                        return $invoker->call([$prompt, 'handle']);
                    } finally {
                        McpContainerBindings::releaseRequest($container);
                    }
                },
                $request,
            );

            if (is_iterable($response)) {
                $recorded = true;

                return AuditRecorder::wrapStream($recorder, $name, $arguments, $this->toJsonRpcStreamedResponse($request, $response, $this->serializable($prompt)));
            }

            $result = $this->toJsonRpcResponse($request, $response, $this->serializable($prompt));
            $recorder?->record($name, 'ok', $arguments);
            $recorded = true;

            return $result;
        } catch (JsonRpcException $exception) {
            $recorder?->record(
                $name,
                $exception->getCode() === -32602 ? 'invalid' : 'error',
                $arguments,
                $exception->getMessage(),
            );

            throw $exception;
        } catch (Throwable $throwable) {
            if (!$recorded) {
                $recorder?->record($name, 'error', $arguments, $throwable->getMessage());
            }

            throw $throwable;
        }
    }

    /**
     * Validate that every required prompt argument was supplied.
     *
     * @param \Crustum\Mcp\Server\Prompt $prompt Prompt instance
     * @param \Crustum\Mcp\Transport\JsonRpcRequest $request JSON-RPC request
     * @return void
     * @throws \Crustum\Mcp\Exception\JsonRpcException When a required argument is missing
     */
    protected function validateRequiredArguments(Prompt $prompt, JsonRpcRequest $request): void
    {
        $arguments = $request->get('arguments');
        $arguments = is_array($arguments) ? $arguments : [];

        $missing = (new Collection($prompt->arguments()))
            ->filter(fn(Argument $argument): bool => $argument->required)
            ->reject(fn(Argument $argument): bool => isset($arguments[$argument->name]))
            ->map(fn(Argument $argument): string => $argument->name)
            ->values();

        if (!$missing->isEmpty()) {
            throw new JsonRpcException(
                "Missing required arguments [{$missing->implode(', ')}] for prompt [{$prompt->name()}].",
                -32602,
                $request->id,
            );
        }
    }

    /**
     * Build the JSON-RPC serializer for prompt responses.
     *
     * @param \Crustum\Mcp\Server\Prompt $prompt Prompt instance
     * @return callable(\Crustum\Mcp\ResponseFactory): array<string, mixed>
     */
    protected function serializable(Prompt $prompt): callable
    {
        return fn(ResponseFactory $factory): array => $factory->mergeMeta([
            'description' => $prompt->description(),
            'messages' => $factory->responses()->map(fn(Response $response): array => [
                'role' => $response->role()->value,
                'content' => $response->content()->toPrompt($prompt),
            ])->toList(),
        ]);
    }
}
