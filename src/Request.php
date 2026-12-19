<?php
declare(strict_types=1);

namespace Crustum\Mcp;

use Cake\Utility\Hash;
use Cake\Validation\Validator;
use Closure;
use Crustum\JsonSchema\JsonSchema as JsonSchemaFactory;
use Crustum\Mcp\Contracts\Arrayable;
use Crustum\Mcp\Enums\ClientCapability;
use Crustum\Mcp\Enums\ElicitationAction;
use Crustum\Mcp\Enums\Extension;
use Crustum\Mcp\Enums\MetaKey;
use Crustum\Mcp\Exception\InputRequiredException;
use Crustum\Mcp\Server\Elicitations\ElicitResponse;
use Crustum\Mcp\Support\ValidationMessages;
use Crustum\Mcp\Trait\ConditionableTrait;
use Crustum\Mcp\Trait\InteractsWithDataTrait;
use Crustum\Mcp\Trait\MacroableTrait;
use InvalidArgumentException;

/**
 * MCP tool, resource, and prompt request payload.
 *
 * @implements \Crustum\Mcp\Contracts\Arrayable<string, mixed>
 */
class Request implements Arrayable
{
    use ConditionableTrait;
    use InteractsWithDataTrait;
    use MacroableTrait;

    /**
     * Request arguments.
     *
     * @var array<string, mixed>
     */
    protected array $arguments = [];

    /**
     * Request metadata.
     *
     * @var array<string, mixed>|null
     */
    protected ?array $meta = null;

    /**
     * Resource URI.
     *
     * @var string|null
     */
    protected ?string $uri = null;

    /**
     * Optional principal resolved by host listeners.
     *
     * @var mixed
     */
    protected mixed $identity = null;

    /**
     * Input responses carried by a sealed request state.
     *
     * @var array<string, mixed>
     */
    protected array $inputResponses = [];

    /**
     * Handler state sealed into the request state.
     *
     * @var array<string, mixed>
     */
    protected array $state = [];

    /**
     * Default-key elicitations issued from this request instance.
     *
     * @var int
     */
    protected int $elicitations = 0;

    /**
     * Create a new MCP request instance.
     *
     * @param array<string, mixed> $arguments Request arguments
     * @param array<string, mixed>|null $meta Request metadata
     * @param string|null $uri Resource URI
     * @param array<string, mixed> $inputResponses Carried input responses
     * @param array<string, mixed> $state Carried handler state
     */
    public function __construct(
        array $arguments = [],
        ?array $meta = null,
        ?string $uri = null,
        array $inputResponses = [],
        array $state = [],
    ) {
        $this->arguments = $arguments;
        $this->meta = $meta;
        $this->uri = $uri;
        $this->inputResponses = $inputResponses;
        $this->state = $state;
    }

    /**
     * Get all or selected request arguments.
     *
     * @param array-key|array<array-key, string>|null $keys Keys to retrieve
     * @return array<string, mixed>
     */
    public function all(mixed $keys = null): array
    {
        if ($keys === null) {
            return $this->data();
        }

        $keyList = is_array($keys) ? $keys : func_get_args();

        return array_intersect_key($this->data(), array_flip($keyList));
    }

    /**
     * Get request argument data.
     *
     * @param string|null $key Argument key
     * @param mixed $default Default value
     * @return mixed
     */
    protected function data(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->arguments;
        }

        if ($this->isWildcardPath($key)) {
            $matches = Hash::extract($this->arguments, $key);

            return $matches === [] ? $default : $matches;
        }

        return Hash::get($this->arguments, $key, $default);
    }

    /**
     * Whether the key uses `Hash` wildcard matchers (`{n}`, `{s}`, `{*}`).
     *
     * @param string $key Argument key
     * @return bool
     */
    protected function isWildcardPath(string $key): bool
    {
        return str_contains($key, '{n}') || str_contains($key, '{s}') || str_contains($key, '{*}');
    }

    /**
     * Get a request argument value.
     *
     * @param string $key Argument key
     * @param mixed $default Default value
     * @return mixed
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data($key, $default);
    }

    /**
     * Get the principal resolved for this MCP request.
     *
     * @return mixed
     */
    public function getIdentity(): mixed
    {
        return $this->identity;
    }

    /**
     * Set the principal for this MCP request.
     *
     * @param mixed $identity Resolved principal
     * @return void
     */
    public function setIdentity(mixed $identity): void
    {
        $this->identity = $identity;
    }

    /**
     * Merge additional arguments into the request.
     *
     * @param array<string, mixed> $data Arguments to merge
     * @return static
     */
    public function merge(array $data): static
    {
        $this->arguments = array_merge($this->arguments, $data);

        return $this;
    }

    /**
     * Get the request arguments as an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->arguments;
    }

    /**
     * Validate request arguments with a CakePHP validator.
     *
     * @param \Cake\Validation\Validator $validator Validator instance
     * @return array<string, mixed>
     * @throws \Crustum\Mcp\Exception\ValidationException
     */
    public function validateWith(Validator $validator): array
    {
        return ValidationMessages::validate($this->all(), $validator);
    }

    /**
     * Get request metadata.
     *
     * @return array<string, mixed>|null
     */
    public function meta(): ?array
    {
        return $this->meta;
    }

    /**
     * Determine whether the client declares support for a capability.
     *
     * Dotted paths address nested client capabilities; a boolean declaration
     * is returned as-is, any other array counts as supported. A bare empty
     * `elicitation` declaration counts as form elicitation support.
     *
     * @param \Crustum\Mcp\Enums\ClientCapability|string $capability Capability or dotted path
     * @return bool
     */
    public function clientSupports(ClientCapability|string $capability): bool
    {
        $capability = $capability instanceof ClientCapability ? $capability->value : $capability;
        $capabilities = $this->meta[MetaKey::CLIENT_CAPABILITIES->value] ?? [];

        if (!is_array($capabilities)) {
            $capabilities = [];
        }

        if ($capability === ClientCapability::ElicitationForm->value && ($capabilities['elicitation'] ?? null) === []) {
            return true;
        }

        $declared = Hash::get($capabilities, $capability);

        return is_bool($declared) ? $declared : is_array($declared);
    }

    /**
     * Determine whether the client declares support for an extension id.
     *
     * @param \Crustum\Mcp\Enums\Extension|string $extension Extension enum or id
     * @return bool
     */
    public function clientSupportsExtension(Extension|string $extension): bool
    {
        $extension = $extension instanceof Extension ? $extension->value : $extension;
        $capabilities = $this->meta[MetaKey::CLIENT_CAPABILITIES->value] ?? [];
        $extensions = is_array($capabilities) ? ($capabilities['extensions'] ?? []) : [];

        return is_array($extensions) && is_array($extensions[$extension] ?? null);
    }

    /**
     * Get the resource URI.
     *
     * @return string|null
     */
    public function uri(): ?string
    {
        return $this->uri;
    }

    /**
     * Get the input responses carried by the sealed request state.
     *
     * @return array<string, mixed>
     */
    public function inputResponses(): array
    {
        return $this->inputResponses;
    }

    /**
     * Get the handler state carried by the sealed request state.
     *
     * @return array<string, mixed>
     */
    public function state(): array
    {
        return $this->state;
    }

    /**
     * Share handler state and the elicitation counter with another request.
     *
     * @param \Crustum\Mcp\Request $request Request to share state with
     * @return void
     */
    public function shareStateWith(self $request): void
    {
        $this->state = &$request->state;
        $this->elicitations = &$request->elicitations;
    }

    /**
     * Remember a JSON-serializable value across elicitation rounds.
     *
     * @param string $key State key
     * @param \Closure $callback Factory invoked once per round when the key is absent
     * @return mixed
     * @throws \InvalidArgumentException When the remembered value is not JSON serializable
     */
    public function remember(string $key, Closure $callback): mixed
    {
        if (!array_key_exists($key, $this->state)) {
            $value = $callback();
            $leaves = [];
            $walk = static function (mixed $item) use (&$walk, &$leaves): void {
                if (is_array($item)) {
                    foreach ($item as $child) {
                        $walk($child);
                    }

                    return;
                }

                $leaves[] = $item;
            };
            $walk($value);

            foreach ($leaves as $leaf) {
                if ($leaf !== null && !is_scalar($leaf)) {
                    throw new InvalidArgumentException("The remembered [{$key}] value must be JSON serializable.");
                }
            }

            $this->state[$key] = $value;
        }

        return $this->state[$key];
    }

    /**
     * Ask the client for input through a form elicitation.
     *
     * Throws when no carried response answers the request; the server converts
     * the exception into an input-required result and the client round-trip
     * carries the answer back in the sealed request state.
     *
     * @param string $message Elicitation message
     * @param \Closure|array<string, mixed> $schema Schema builder closure or schema array
     * @param string|null $key Input response key, derived from the request when null
     * @return \Crustum\Mcp\Server\Elicitations\ElicitResponse
     * @throws \Crustum\Mcp\Exception\InputRequiredException When the client must still answer
     */
    public function ask(string $message, Closure|array $schema, ?string $key = null): ElicitResponse
    {
        $requestedSchema = $schema instanceof Closure
            ? JsonSchemaFactory::object($schema)->toArray()
            : $schema;

        ElicitResponse::assertFormSchema($requestedSchema);

        $properties = (array)($requestedSchema['properties'] ?? []);
        $required = (array)($requestedSchema['required'] ?? []);

        $requestedSchema['type'] ??= 'object';
        $requestedSchema['properties'] = (object)$properties;

        $response = ElicitResponse::from($this->resolveInput([
            'method' => 'elicitation/create',
            'params' => [
                'mode' => 'form',
                'message' => $message,
                'requestedSchema' => $requestedSchema,
            ],
        ], $key));

        return $response->accepted()
            ? new ElicitResponse(ElicitationAction::Accept, $response->validate(ElicitResponse::rulesFor($properties, $required)))
            : $response;
    }

    /**
     * Whether the client declared form elicitation support.
     *
     * @return bool
     */
    public function canAsk(): bool
    {
        return $this->clientSupports(ClientCapability::ElicitationForm);
    }

    /**
     * Resolve a carried input response or throw for a fresh round.
     *
     * @param array{method: string, params: array<string, mixed>} $inputRequest Input request payload
     * @param string|null $key Input response key
     * @return array<string, mixed>
     * @throws \Crustum\Mcp\Exception\InputRequiredException When no carried response matches
     */
    protected function resolveInput(array $inputRequest, ?string $key): array
    {
        $key ??= hash('sha256', json_encode([$inputRequest['method'], array_diff_key($inputRequest['params'], ['message' => true])]) . $this->elicitations++);

        if (array_key_exists($key, $this->inputResponses)) {
            $response = $this->inputResponses[$key];

            return is_array($response) ? $response : [];
        }

        throw new InputRequiredException([$key => $inputRequest], $this->inputResponses, $this->state);
    }

    /**
     * Set the carried input responses.
     *
     * @param array<string, mixed> $inputResponses Input responses
     * @return void
     */
    public function setInputResponses(array $inputResponses): void
    {
        $this->inputResponses = $inputResponses;
    }

    /**
     * Set request arguments.
     *
     * @param array<string, mixed> $arguments Request arguments
     * @return void
     */
    public function setArguments(array $arguments): void
    {
        $this->arguments = $arguments;
    }

    /**
     * Set request metadata.
     *
     * @param array<string, mixed>|null $meta Request metadata
     * @return void
     */
    public function setMeta(?array $meta): void
    {
        $this->meta = $meta;
    }

    /**
     * Set the resource URI.
     *
     * @param string|null $uri Resource URI
     * @return void
     */
    public function setUri(?string $uri): void
    {
        $this->uri = $uri;
    }
}
