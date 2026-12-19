<?php
declare(strict_types=1);

namespace Crustum\Mcp\Transport;

use Cake\I18n\DateTime;
use Cake\Utility\Security;
use Cake\Validation\Validator;
use Crustum\Mcp\Contracts\Arrayable;
use Crustum\Mcp\Enums\ErrorCode;
use Crustum\Mcp\Enums\MetaKey;
use Crustum\Mcp\Enums\RequestHeader;
use Crustum\Mcp\Exception\JsonRpcException;
use Crustum\Mcp\Exception\ValidationException;
use Crustum\Mcp\Request;
use Crustum\Mcp\Server\Elicitations\ElicitResponse;
use Crustum\Mcp\Server\McpRequestBuilder;
use Crustum\Mcp\Support\ContainerRegistry;
use Crustum\Mcp\Support\McpContainerBindings;
use Crustum\Mcp\Support\ValidationMessages;
use JsonException;
use Throwable;

/**
 * JSON-RPC request message.
 *
 * @implements \Crustum\Mcp\Contracts\Arrayable<string, mixed>
 */
class JsonRpcRequest implements Arrayable
{
    /**
     * Seconds a sealed request state stays valid.
     *
     * @var int
     */
    protected const REQUEST_STATE_TTL = 3600;

    /**
     * Memoized request-state scope hash.
     *
     * @var string|null
     */
    private ?string $scope = null;

    /**
     * Server class the request state is bound to.
     *
     * @var string|null
     */
    private ?string $server = null;

    /**
     * Create a new JSON-RPC request.
     *
     * @param string|int $id Request identifier
     * @param string $method Request method name
     * @param array<string, mixed> $params Request parameters
     */
    public function __construct(
        public int|string $id,
        public string $method,
        public array $params,
    ) {
    }

    /**
     * Create a request from a raw JSON-RPC payload.
     *
     * @param array{id: mixed, jsonrpc?: mixed, method?: mixed, params?: mixed} $jsonRequest Raw JSON-RPC payload
     * @return self
     * @throws \Crustum\Mcp\Exception\JsonRpcException
     */
    public static function from(array $jsonRequest): self
    {
        $requestId = $jsonRequest['id'];

        if (!is_int($jsonRequest['id']) && !is_string($jsonRequest['id'])) {
            throw new JsonRpcException('Invalid Request: The [id] member must be a string, number.', -32600, $requestId);
        }

        if (!isset($jsonRequest['jsonrpc']) || $jsonRequest['jsonrpc'] !== '2.0') {
            throw new JsonRpcException('Invalid Request: The [jsonrpc] member must be exactly [2.0].', -32600, $requestId);
        }

        if (!isset($jsonRequest['method']) || !is_string($jsonRequest['method'])) {
            throw new JsonRpcException('Invalid Request: The [method] member is required and must be a string.', -32600, $requestId);
        }

        if (array_key_exists('params', $jsonRequest) && !self::isObject($jsonRequest['params'])) {
            throw new JsonRpcException('Invalid params: The [params] member must be an object.', -32602, $requestId);
        }

        return new self(
            id: $requestId,
            method: $jsonRequest['method'],
            params: $jsonRequest['params'] ?? [],
        );
    }

    /**
     * Whether the value is a JSON object (associative or empty array).
     *
     * @param mixed $value Candidate value
     * @return bool
     */
    private static function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }

    /**
     * Get the pagination cursor from request parameters.
     *
     * @return string|null
     */
    public function cursor(): ?string
    {
        $cursor = $this->get('cursor');

        return is_string($cursor) ? $cursor : null;
    }

    /**
     * Get a request parameter value.
     *
     * @param string $key Parameter key
     * @param mixed $default Default value
     * @return mixed
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->params[$key] ?? $default;
    }

    /**
     * Validate request parameters with a CakePHP validator.
     *
     * @param \Cake\Validation\Validator $validator Parameter validator
     * @return array<string, mixed> Validated parameters
     * @throws \Crustum\Mcp\Exception\JsonRpcException
     */
    public function validate(Validator $validator): array
    {
        try {
            return ValidationMessages::validate($this->params, $validator);
        } catch (ValidationException $validationException) {
            throw new JsonRpcException(
                ValidationMessages::from($validationException),
                ErrorCode::INVALID_PARAMS->value,
                $this->id,
            );
        }
    }

    /**
     * Get request metadata from parameters.
     *
     * @return array<string, mixed>|null
     */
    public function meta(): ?array
    {
        return isset($this->params['_meta']) && self::isObject($this->params['_meta']) ? $this->params['_meta'] : null;
    }

    /**
     * Whether the request is a legacy client message without protocol metadata.
     *
     * A request carrying either the protocol version or the client capabilities
     * member in its `_meta` is treated as a modern protocol request.
     *
     * @return bool
     */
    public function isLegacy(): bool
    {
        $meta = $this->meta() ?? [];

        return !array_key_exists(MetaKey::PROTOCOL_VERSION->value, $meta)
            && !array_key_exists(MetaKey::CLIENT_CAPABILITIES->value, $meta);
    }

    /**
     * Get the headers this request mirrors onto the HTTP transport.
     *
     * @return array<string, string>
     */
    public function mirroredHeaders(): array
    {
        $headers = [RequestHeader::METHOD->value => $this->method];
        $name = $this->name();

        if ($name !== null) {
            $headers[RequestHeader::NAME->value] = (string)new HeaderValue($name);
        }

        return $headers;
    }

    /**
     * Get the named target of the request when it references one.
     *
     * @return string|null
     */
    public function name(): ?string
    {
        $key = $this->nameKey();

        if ($key === null) {
            return null;
        }

        $name = $this->get($key);

        return is_string($name) ? $name : null;
    }

    /**
     * Whether the request references a named target that must be mirrored.
     *
     * @return bool
     */
    public function requiresName(): bool
    {
        return $this->nameKey() !== null;
    }

    /**
     * Get the parameter key that names this request's target.
     *
     * @return string|null
     */
    private function nameKey(): ?string
    {
        return match ($this->method) {
            'tools/call', 'prompts/get' => 'name',
            'resources/read' => 'uri',
            'tasks/get', 'tasks/update', 'tasks/cancel' => 'taskId',
            default => null,
        };
    }

    /**
     * Bind the request state scope to a server class.
     *
     * @param string $server Server class name
     * @return static
     */
    public function forServer(string $server): static
    {
        $this->server = $server;
        $this->scope = null;

        return $this;
    }

    /**
     * Convert the JSON-RPC request to an MCP request object.
     *
     * @return \Crustum\Mcp\Request
     * @throws \Crustum\Mcp\Exception\JsonRpcException
     */
    public function toRequest(): Request
    {
        if (array_key_exists('arguments', $this->params)) {
            $arguments = $this->params['arguments'];

            if (!self::isObject($arguments)) {
                throw new JsonRpcException('Invalid params: The [arguments] member must be an object.', -32602, $this->id);
            }
        } else {
            $arguments = [];
        }

        $payload = $this->requestState();
        $inputResponses = $this->inputResponses();

        $sealed = is_array($payload['inputResponses'] ?? null) ? $payload['inputResponses'] : [];
        $issued = is_array($payload['issued'] ?? null) ? $payload['issued'] : [];

        $answered = array_intersect_key($inputResponses, $issued);

        foreach ($answered as $key => $inputResponse) {
            if (($issued[$key] ?? null) === 'elicitation/create') {
                try {
                    ElicitResponse::from(is_array($inputResponse) ? $inputResponse : []);
                } catch (JsonRpcException $jsonRpcException) {
                    throw new JsonRpcException($jsonRpcException->getMessage(), -32602, $this->id);
                }
            }
        }

        return new Request(
            arguments: $arguments,
            meta: $this->meta(),
            inputResponses: $sealed + $answered,
            state: is_array($payload['state'] ?? null) ? $payload['state'] : [],
        );
    }

    /**
     * Get the input responses carried by the request parameters.
     *
     * @return array<string, mixed>
     * @throws \Crustum\Mcp\Exception\JsonRpcException When the member is not an object
     */
    private function inputResponses(): array
    {
        if (!array_key_exists('inputResponses', $this->params)) {
            return [];
        }

        $inputResponses = $this->params['inputResponses'];

        if (!self::isObject($inputResponses)) {
            throw new JsonRpcException('Invalid params: The [inputResponses] member must be an object.', -32602, $this->id);
        }

        foreach ($inputResponses as $key => $inputResponse) {
            if (!self::isObject($inputResponse)) {
                throw new JsonRpcException("Invalid params: The [inputResponses.{$key}] member must be an object.", -32602, $this->id);
            }
        }

        return $inputResponses;
    }

    /**
     * Seal input responses and handler state into a request state token.
     *
     * @param array<array-key, mixed> $inputResponses Sealed input responses
     * @param array<string, mixed> $state Handler state
     * @param array<array-key, string> $issued Input request methods by key
     * @return string
     * @throws \JsonException
     */
    public function encodeRequestState(array $inputResponses, array $state = [], array $issued = []): string
    {
        $payload = json_encode([
            'scope' => $this->scope(),
            'expiresAt' => DateTime::now()->getTimestamp() + static::REQUEST_STATE_TTL,
            'inputResponses' => $inputResponses,
            'state' => $state,
            'issued' => $issued,
        ], JSON_THROW_ON_ERROR);

        $cipher = Security::encrypt($payload, Security::getSalt());

        return rtrim(strtr(base64_encode($cipher), '+/', '-_'), '=');
    }

    /**
     * Decode and verify the sealed request state.
     *
     * @return array<string, mixed>
     * @throws \Crustum\Mcp\Exception\JsonRpcException When the state is malformed, foreign or expired
     */
    private function requestState(): array
    {
        if (!array_key_exists('requestState', $this->params)) {
            return [];
        }

        $requestState = $this->params['requestState'];

        if (!is_string($requestState)) {
            throw new JsonRpcException('Invalid params: The [requestState] member must be a string.', -32602, $this->id);
        }

        try {
            $cipher = base64_decode(strtr($requestState, '-_', '+/'), true);

            if (!is_string($cipher) || $cipher === '') {
                throw new JsonException('Ciphertext is empty.');
            }

            $json = Security::decrypt($cipher, Security::getSalt());

            if (!is_string($json) || $json === '') {
                throw new JsonException('Plaintext is empty.');
            }

            $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new JsonRpcException('Invalid params: The [requestState] member failed integrity verification.', -32602, $this->id);
        }

        if (!is_array($payload) || !hash_equals($this->scope(), is_string($payload['scope'] ?? null) ? $payload['scope'] : '')) {
            throw new JsonRpcException('Invalid params: The [requestState] member was issued for a different request.', -32602, $this->id);
        }

        if (!is_int($payload['expiresAt'] ?? null) || $payload['expiresAt'] < DateTime::now()->getTimestamp()) {
            throw new JsonRpcException('Invalid params: The [requestState] member has expired.', -32602, $this->id);
        }

        return $payload;
    }

    /**
     * Compute the scope hash binding a request state to this request.
     *
     * @return string
     * @throws \JsonException
     */
    private function scope(): string
    {
        if ($this->scope !== null) {
            return $this->scope;
        }

        $arguments = $this->get('arguments');

        return $this->scope = hash('sha256', json_encode([
            $this->server,
            $this->method,
            $this->get('name'),
            $this->get('uri'),
            self::canonicalize(is_array($arguments) ? $arguments : []),
            $this->scopeUserId(),
            $this->scopeClientId(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Resolve the identity bound to the current dispatch, when any.
     *
     * @return mixed
     */
    private function scopeIdentity(): mixed
    {
        $container = ContainerRegistry::getInstance();

        if ($container->has(McpContainerBindings::REQUEST)) {
            $bound = $container->get(McpContainerBindings::REQUEST);

            if ($bound instanceof Request) {
                return $bound->getIdentity();
            }
        }

        $httpRequest = McpRequestBuilder::httpRequest();

        return $httpRequest?->getAttribute('identity');
    }

    /**
     * Resolve the principal identifier for the request-state scope.
     *
     * @return string|null
     */
    private function scopeUserId(): ?string
    {
        $identity = $this->scopeIdentity();

        if (is_object($identity) && method_exists($identity, 'getIdentifier')) {
            $identifier = $identity->getIdentifier();

            return is_scalar($identifier) ? (string)$identifier : null;
        }

        if (is_array($identity)) {
            $identifier = $identity['id'] ?? null;

            return is_scalar($identifier) ? (string)$identifier : null;
        }

        return is_scalar($identity) ? (string)$identity : null;
    }

    /**
     * Resolve the OAuth client identifier for the request-state scope.
     *
     * @return string|null
     */
    private function scopeClientId(): ?string
    {
        $identity = $this->scopeIdentity();
        $token = null;

        if (is_object($identity) && method_exists($identity, 'token')) {
            $token = $identity->token();
        } elseif (is_array($identity)) {
            $token = $identity['token'] ?? $identity;
        }

        $clientId = is_array($token) ? ($token['client_id'] ?? null) : ($token->client_id ?? null);

        return is_scalar($clientId) ? (string)$clientId : null;
    }

    /**
     * Recursively sort argument keys for stable scope hashing.
     *
     * @param array<array-key, mixed> $arguments Request arguments
     * @return array<array-key, mixed>
     */
    private static function canonicalize(array $arguments): array
    {
        ksort($arguments);

        return array_map(static fn(mixed $value): mixed => is_array($value) ? self::canonicalize($value) : $value, $arguments);
    }

    /**
     * Get the request as an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $this->id,
            'method' => $this->method,
            ...$this->params === [] ? [] : ['params' => $this->params],
        ];
    }

    /**
     * Encode the request as JSON.
     *
     * @param int $options JSON encode options
     * @return string
     * @throws \JsonException
     */
    public function toJson(int $options = 0): string
    {
        return json_encode($this->toArray(), $options | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
