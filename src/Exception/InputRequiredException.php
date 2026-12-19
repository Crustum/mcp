<?php
declare(strict_types=1);

namespace Crustum\Mcp\Exception;

use Cake\Utility\Hash;
use Crustum\Mcp\Enums\ClientCapability;
use Crustum\Mcp\Enums\ErrorCode;
use Crustum\Mcp\Enums\ProtocolVersion;
use Crustum\Mcp\Request;
use Crustum\Mcp\Transport\JsonRpcRequest;
use Crustum\Mcp\Transport\JsonRpcResponse;
use Exception;
use InvalidArgumentException;

/**
 * Raised by handlers that need additional client input before responding.
 */
class InputRequiredException extends Exception
{
    /**
     * Methods that may request additional input.
     *
     * @var array<int, string>
     */
    protected const SUPPORTED_METHODS = ['tools/call', 'prompts/get', 'resources/read'];

    /**
     * @param array<array-key, array{method: string, params?: array<string, mixed>}> $inputRequests Input requests to issue
     * @param array<array-key, mixed> $inputResponses Already collected input responses
     * @param array<string, mixed> $state Handler state to seal into the request state
     */
    public function __construct(
        protected array $inputRequests,
        protected array $inputResponses = [],
        protected array $state = [],
    ) {
        parent::__construct('Additional input is required.');
    }

    /**
     * Get the input requests to issue.
     *
     * @return array<array-key, array{method: string, params?: array<string, mixed>}>
     */
    public function inputRequests(): array
    {
        return $this->inputRequests;
    }

    /**
     * Get the handler state carried by this exception.
     *
     * @return array<string, mixed>
     */
    public function state(): array
    {
        return $this->state;
    }

    /**
     * Convert this exception into an input-required JSON-RPC result.
     *
     * @param \Crustum\Mcp\Transport\JsonRpcRequest $request JSON-RPC request
     * @return \Crustum\Mcp\Transport\JsonRpcResponse
     * @throws \Crustum\Mcp\Exception\JsonRpcException When the method, protocol or client capabilities refuse input requests
     */
    public function toJsonRpcResponse(JsonRpcRequest $request): JsonRpcResponse
    {
        if (!in_array($request->method, static::SUPPORTED_METHODS, true)) {
            throw new JsonRpcException(
                "The [{$request->method}] method may not request additional input.",
                ErrorCode::INTERNAL_ERROR->value,
                $request->id,
            );
        }

        $this->assertProtocolSupportsInputRequests($request);
        $this->assertClientSupportsEveryInputRequest($request);

        $carried = $request->toRequest();

        $requests = [];

        foreach ($this->inputRequests as $key => $inputRequest) {
            $requests[$key] = [
                ...$inputRequest,
                'params' => ($inputRequest['params'] ?? []) === [] ? (object)[] : $inputRequest['params'],
            ];
        }

        $methods = [];

        foreach ($this->inputRequests as $key => $inputRequest) {
            $methods[$key] = $inputRequest['method'];
        }

        return JsonRpcResponse::result($request->id, [
            'resultType' => 'input_required',
            'inputRequests' => (object)$requests,
            'requestState' => $request->encodeRequestState(
                $this->inputResponses + $carried->inputResponses(),
                $this->state + $carried->state(),
                $methods,
            ),
        ]);
    }

    /**
     * Refuse input requests from legacy clients.
     *
     * @param \Crustum\Mcp\Transport\JsonRpcRequest $request JSON-RPC request
     * @return void
     * @throws \Crustum\Mcp\Exception\JsonRpcException When the client speaks a legacy protocol version
     */
    protected function assertProtocolSupportsInputRequests(JsonRpcRequest $request): void
    {
        if (!$request->isLegacy()) {
            return;
        }

        throw new JsonRpcException(
            sprintf('This request requires additional input, which needs protocol version [%s] or later.', ProtocolVersion::V2026_07_28->value),
            ErrorCode::INVALID_REQUEST->value,
            $request->id,
        );
    }

    /**
     * Refuse input requests the client did not declare capabilities for.
     *
     * @param \Crustum\Mcp\Transport\JsonRpcRequest $request JSON-RPC request
     * @return void
     * @throws \Crustum\Mcp\Exception\JsonRpcException When a required capability is missing
     */
    protected function assertClientSupportsEveryInputRequest(JsonRpcRequest $request): void
    {
        $client = new Request(meta: $request->meta());
        $missing = [];

        foreach ($this->inputRequests as $inputRequest) {
            $capability = static::requiredCapability($inputRequest);

            if (!$client->clientSupports($capability)) {
                $missing = Hash::insert($missing, $capability->value, (object)[]);
            }
        }

        if ($missing === []) {
            return;
        }

        throw new JsonRpcException(
            'The client did not declare the capabilities this request requires.',
            ErrorCode::MISSING_REQUIRED_CLIENT_CAPABILITY->value,
            $request->id,
            ['requiredCapabilities' => $missing],
        );
    }

    /**
     * Resolve the client capability an input request requires.
     *
     * @param array<string, mixed> $inputRequest Input request payload
     * @return \Crustum\Mcp\Enums\ClientCapability
     * @throws \InvalidArgumentException When the input request method is not supported
     */
    protected static function requiredCapability(array $inputRequest): ClientCapability
    {
        $params = $inputRequest['params'] ?? [];
        $method = $inputRequest['method'] ?? null;

        return match ($method) {
            'elicitation/create' => ($params['mode'] ?? 'form') === 'url' ? ClientCapability::ElicitationUrl : ClientCapability::ElicitationForm,
            'sampling/createMessage' => isset($params['tools']) || isset($params['toolChoice']) ? ClientCapability::SamplingTools : ClientCapability::Sampling,
            'roots/list' => ClientCapability::Roots,
            default => throw new InvalidArgumentException(sprintf(
                'The [%s] input request is not supported. Input requests must be one of [elicitation/create, sampling/createMessage, roots/list].',
                is_string($method) ? $method : get_debug_type($method),
            )),
        };
    }
}
