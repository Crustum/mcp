<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Elicitations;

use ArrayAccess;
use Closure;
use Crustum\Mcp\Enums\ElicitationAction;
use Crustum\Mcp\Exception\JsonRpcException;
use Crustum\Mcp\Exception\ValidationException;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;

/**
 * Response to a form elicitation, read through validated accessors.
 *
 * @implements \ArrayAccess<string, mixed>
 */
class ElicitResponse implements ArrayAccess
{
    /**
     * @var array<int, string>
     */
    protected const PRIMITIVE_TYPES = ['string', 'number', 'integer', 'boolean'];

    /**
     * @param \Crustum\Mcp\Enums\ElicitationAction|null $action Client action
     * @param array<string, mixed> $content Submitted content
     */
    public function __construct(
        protected ?ElicitationAction $action = null,
        protected array $content = [],
    ) {
    }

    /**
     * Build a response from a decoded input response payload.
     *
     * @param array<string, mixed> $response Decoded input response
     * @return self
     * @throws \Crustum\Mcp\Exception\JsonRpcException When the action or content is invalid
     */
    public static function from(array $response): self
    {
        $action = $response['action'] ?? null;
        $resolved = ElicitationAction::tryFrom(is_string($action) ? $action : '');

        if ($resolved === null) {
            throw new JsonRpcException(sprintf(
                'Invalid params: The elicitation response action [%s] must be one of [accept, decline, cancel].',
                is_string($action) ? $action : get_debug_type($action),
            ), -32602);
        }

        $content = $response['content'] ?? null;

        if ($resolved === ElicitationAction::Accept && $content !== null && !is_array($content)) {
            throw new JsonRpcException('Invalid params: The elicitation response content must be an object.', -32602);
        }

        return new self($resolved, is_array($content) ? $content : []);
    }

    /**
     * Get the client action.
     *
     * @return \Crustum\Mcp\Enums\ElicitationAction|null
     */
    public function action(): ?ElicitationAction
    {
        return $this->action;
    }

    /**
     * Whether the elicitation was accepted.
     *
     * @return bool
     */
    public function accepted(): bool
    {
        return $this->action === ElicitationAction::Accept;
    }

    /**
     * Whether the elicitation was declined.
     *
     * @return bool
     */
    public function declined(): bool
    {
        return $this->action === ElicitationAction::Decline;
    }

    /**
     * Whether the elicitation was cancelled.
     *
     * @return bool
     */
    public function cancelled(): bool
    {
        return $this->action === ElicitationAction::Cancel;
    }

    /**
     * Get a content value, rejecting reads that were not accepted.
     *
     * @param string $key Content key
     * @param mixed $default Default value when the key is missing
     * @return mixed
     */
    public function get(string $key, mixed $default = null): mixed
    {
        if (!$this->accepted()) {
            return func_num_args() > 1 ? $default : $this->reject();
        }

        return $this->content[$key] ?? $default;
    }

    /**
     * Assert a form elicitation schema stays within the restricted grammar.
     *
     * @param array<string, mixed> $schema Requested schema
     * @return void
     * @throws \InvalidArgumentException When the schema is not allowed
     */
    public static function assertFormSchema(array $schema): void
    {
        if (($schema['type'] ?? 'object') !== 'object') {
            throw new InvalidArgumentException('Form elicitation schemas must declare a root type of [object].');
        }

        $properties = (array)($schema['properties'] ?? []);

        foreach ($properties as $name => $property) {
            $type = is_array($property) ? $property['type'] ?? null : null;

            if ($type === 'object') {
                throw new InvalidArgumentException("The [{$name}] property must be a primitive. Form elicitation schemas may not nest objects.");
            }

            if ($type === 'array') {
                $items = is_array($property['items'] ?? null) ? $property['items'] : [];
                $allowed = $items['enum'] ?? $items['anyOf'] ?? null;

                if (!is_array($allowed) || $allowed === []) {
                    throw new InvalidArgumentException("The [{$name}] property must be an enum array. Form elicitation schemas only allow arrays of enum values.");
                }

                continue;
            }

            if (!in_array($type, static::PRIMITIVE_TYPES, true)) {
                throw new InvalidArgumentException("The [{$name}] property must declare one of the [" . implode(', ', static::PRIMITIVE_TYPES) . '] types.');
            }
        }

        foreach ((array)($schema['required'] ?? []) as $name) {
            if (!is_string($name) || !array_key_exists($name, $properties)) {
                throw new InvalidArgumentException('The [required] member may only list declared properties.');
            }
        }
    }

    /**
     * Build validation rules for the declared form properties.
     *
     * @param array<string, mixed> $properties Requested schema properties
     * @param array<array-key, mixed> $required Required property names
     * @return array<string, array<int, mixed>>
     */
    public static function rulesFor(array $properties, array $required): array
    {
        $types = [
            'string' => 'string',
            'integer' => 'integer',
            'number' => 'numeric',
            'boolean' => 'boolean',
            'array' => 'array',
        ];

        $rules = [];

        foreach ($properties as $name => $property) {
            $property = is_array($property) ? $property : [];
            $type = $property['type'] ?? null;
            $allowed = static::allowedValues($property);
            $min = $property['minLength'] ?? $property['minimum'] ?? $property['minItems'] ?? null;
            $max = $property['maxLength'] ?? $property['maximum'] ?? $property['maxItems'] ?? null;

            $fieldRules = array_values(array_filter([
                in_array($name, $required, true) ? 'present' : 'sometimes',
                is_int($property['minLength'] ?? null) && $property['minLength'] > 0 ? 'required' : null,
                is_string($type) ? $types[$type] ?? null : null,
                is_string($type) ? static::jsonType($type) : null,
                $allowed === null ? null : ['in', $allowed],
                is_scalar($min) ? "min:{$min}" : null,
                is_scalar($max) ? "max:{$max}" : null,
                match ($property['format'] ?? null) {
                    'email' => 'email',
                    'uri' => 'url',
                    'date' => 'date_format:Y-m-d',
                    'date-time' => 'date',
                    default => null,
                },
            ]));

            $rules[(string)$name] = $fieldRules;

            $items = static::allowedValues(is_array($property['items'] ?? null) ? $property['items'] : []);

            if ($items !== null) {
                $rules["{$name}.*"] = [['in', $items]];
            }
        }

        return $rules;
    }

    /**
     * Validate the accepted content against the given rules.
     *
     * Rule lists accept pipe-delimited strings, plain tokens, `in` descriptors
     * (`['in', list]`) and closures receiving the attribute, value and a
     * failure callback.
     *
     * @param array<string, mixed> $rules Validation rules by field
     * @return array<string, mixed>
     * @throws \Crustum\Mcp\Exception\ValidationException When content does not match the rules
     */
    public function validate(array $rules): array
    {
        if (!$this->accepted()) {
            return $this->reject();
        }

        $errors = [];
        $validated = [];

        foreach ($rules as $field => $spec) {
            $fieldRules = static::normalizeRules($spec);

            if (str_ends_with($field, '.*')) {
                $base = substr($field, 0, -2);
                $items = $this->content[$base] ?? null;

                if (is_array($items)) {
                    foreach ($items as $index => $item) {
                        static::applyRules("{$base}.{$index}", $item, true, $fieldRules, $errors);
                    }
                }

                continue;
            }

            $exists = array_key_exists($field, $this->content);
            static::applyRules($field, $this->content[$field] ?? null, $exists, $fieldRules, $errors);

            if ($exists) {
                $validated[$field] = $this->content[$field];
            }
        }

        if ($errors !== []) {
            $messages = [];

            foreach ($errors as $fieldErrors) {
                array_push($messages, ...$fieldErrors);
            }

            throw new ValidationException($errors, $messages === [] ? 'The given data was invalid.' : implode(' ', $messages));
        }

        return $validated;
    }

    /**
     * Normalize a rule spec into a flat rule list.
     *
     * @param mixed $spec Rule specification
     * @return array<int, mixed>
     */
    protected static function normalizeRules(mixed $spec): array
    {
        if (is_string($spec)) {
            return array_values(array_filter(array_map(trim(...), explode('|', $spec))));
        }

        return is_array($spec) ? array_values($spec) : [$spec];
    }

    /**
     * Apply rules for one value, appending failures to the error map.
     *
     * @param string $label Field label used in messages
     * @param mixed $value Field value
     * @param bool $exists Whether the field key exists
     * @param array<int, mixed> $rules Normalized rules
     * @param array<string, array<int, string>> $errors Error map, by reference
     * @return void
     */
    protected static function applyRules(string $label, mixed $value, bool $exists, array $rules, array &$errors): void
    {
        $tokens = [];

        foreach ($rules as $rule) {
            if (is_string($rule)) {
                $tokens[] = $rule;
            }
        }

        if (!$exists) {
            if (in_array('present', $tokens, true)) {
                $errors[$label][] = "The {$label} field must be present.";
            } elseif (in_array('required', $tokens, true) && !in_array('sometimes', $tokens, true)) {
                $errors[$label][] = "The {$label} field is required.";
            }

            return;
        }

        foreach ($rules as $rule) {
            if ($rule instanceof Closure) {
                $fail = static function (string $message) use (&$errors, $label): void {
                    $errors[$label][] = $message;
                };
                $rule($label, $value, $fail);

                continue;
            }

            if (is_array($rule) && ($rule[0] ?? null) === 'in') {
                $allowed = is_array($rule[1] ?? null) ? $rule[1] : [];
                if (!in_array($value, $allowed)) {
                    $errors[$label][] = "The selected {$label} is invalid.";
                }

                continue;
            }

            if (!is_string($rule)) {
                continue;
            }

            static::applyToken($label, $value, $rule, $errors);
        }
    }

    /**
     * Apply a single string rule token.
     *
     * @param string $label Field label used in messages
     * @param mixed $value Field value
     * @param string $token Rule token
     * @param array<string, array<int, string>> $errors Error map, by reference
     * @return void
     */
    protected static function applyToken(string $label, mixed $value, string $token, array &$errors): void
    {
        $fail = static function (string $message) use (&$errors, $label): void {
            $errors[$label][] = $message;
        };

        if ($token === 'present' || $token === 'sometimes') {
            return;
        }

        if ($token === 'required') {
            if ($value === null || $value === '') {
                $fail("The {$label} field is required.");
            }

            return;
        }

        if ($token === 'string') {
            if (!is_string($value)) {
                $fail("The {$label} field must be a string.");
            }

            return;
        }

        if ($token === 'integer') {
            if (!is_int($value) && (!is_string($value) || preg_match('/^-?\d+$/', $value) !== 1)) {
                $fail("The {$label} field must be an integer.");
            }

            return;
        }

        if ($token === 'numeric') {
            if (!is_numeric($value)) {
                $fail("The {$label} field must be a number.");
            }

            return;
        }

        if ($token === 'boolean') {
            if (!in_array($value, [true, false, 1, 0, '1', '0'], true)) {
                $fail("The {$label} field must be true or false.");
            }

            return;
        }

        if ($token === 'array') {
            if (!is_array($value)) {
                $fail("The {$label} field must be an array.");
            }

            return;
        }

        if ($token === 'email') {
            if (!is_string($value) || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                $fail("The {$label} field must be a valid email address.");
            }

            return;
        }

        if ($token === 'url') {
            if (!is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
                $fail("The {$label} field must be a valid URL.");
            }

            return;
        }

        if ($token === 'date') {
            if (!is_string($value) || strtotime($value) === false) {
                $fail("The {$label} field is not a valid date.");
            }

            return;
        }

        if (str_starts_with($token, 'date_format:')) {
            $format = substr($token, strlen('date_format:'));
            $parsed = is_string($value) ? DateTimeImmutable::createFromFormat($format, $value) : false;

            if ($parsed === false || $parsed->format($format) !== $value) {
                $fail("The {$label} field does not match the format {$format}.");
            }

            return;
        }

        if (str_starts_with($token, 'min:') || str_starts_with($token, 'max:')) {
            static::applyLimit($label, $value, $token, $fail);

            return;
        }

        if (str_starts_with($token, 'in:')) {
            $allowed = explode(',', substr($token, 3));

            if (!is_scalar($value) || !in_array((string)$value, $allowed, true)) {
                $fail("The selected {$label} is invalid.");
            }
        }
    }

    /**
     * Apply a min/max size rule.
     *
     * @param string $label Field label used in messages
     * @param mixed $value Field value
     * @param string $token Rule token (`min:N` or `max:N`)
     * @param \Closure $fail Failure callback
     * @return void
     */
    protected static function applyLimit(string $label, mixed $value, string $token, Closure $fail): void
    {
        $isMin = str_starts_with($token, 'min:');
        $limit = substr($token, 4);
        $numericLimit = is_numeric($limit) ? $limit + 0 : 0;

        if (is_array($value)) {
            $size = count($value);
            $unit = ' items';
        } elseif (is_string($value)) {
            $size = mb_strlen($value);
            $unit = ' characters';
        } elseif (is_int($value) || is_float($value)) {
            $size = $value;
            $unit = '';
        } else {
            return;
        }

        if ($isMin && $size < $numericLimit) {
            $fail("The {$label} field must be at least {$limit}{$unit}.");
        }

        if (!$isMin && $size > $numericLimit) {
            $fail("The {$label} field must not be greater than {$limit}{$unit}.");
        }
    }

    /**
     * Build a strict JSON type check rule.
     *
     * @param string $type JSON schema type
     * @return \Closure
     */
    protected static function jsonType(string $type): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($type): void {
            $valid = match ($type) {
                'string' => is_string($value),
                'integer' => is_int($value),
                'number' => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'array' => is_array($value) && array_is_list($value),
                default => true,
            };

            if (!$valid) {
                $fail("The {$attribute} field must be of type {$type}.");
            }
        };
    }

    /**
     * Resolve the allowed enum values of a schema node.
     *
     * @param array<string, mixed> $schema Schema node
     * @return array<int, mixed>|null
     */
    protected static function allowedValues(array $schema): ?array
    {
        if (is_array($schema['enum'] ?? null) && $schema['enum'] !== []) {
            return array_values($schema['enum']);
        }

        foreach (['oneOf', 'anyOf'] as $key) {
            if (!is_array($schema[$key] ?? null)) {
                continue;
            }

            $values = array_values(array_filter(
                array_map(
                    static fn(mixed $option): mixed => is_array($option) ? ($option['const'] ?? null) : null,
                    $schema[$key],
                ),
                static fn(mixed $const): bool => $const !== null,
            ));

            if ($values !== []) {
                return $values;
            }
        }

        return null;
    }

    /**
     * Reject reads on a response that was not accepted.
     *
     * @return never
     */
    protected function reject(): never
    {
        throw new LogicException(sprintf(
            'The elicitation was not accepted. Check accepted() before reading the response [action: %s].',
            $this->action instanceof ElicitationAction ? $this->action->value : 'missing',
        ));
    }

    /**
     * Whether a content key exists.
     *
     * @param string $offset Content key
     * @return bool
     */
    public function offsetExists(mixed $offset): bool
    {
        return $this->accepted() && isset($this->content[$offset]);
    }

    /**
     * Get a content value by array access.
     *
     * @param string $offset Content key
     * @return mixed
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->get((string)$offset);
    }

    /**
     * Get the accepted content.
     *
     * @return array<string, mixed>
     */
    public function content(): array
    {
        return $this->accepted() ? $this->content : [];
    }

    /**
     * Elicitation responses are immutable.
     *
     * @param string $offset Content key
     * @param mixed $value New value
     * @return void
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new LogicException('Elicitation responses are immutable.');
    }

    /**
     * Elicitation responses are immutable.
     *
     * @param string $offset Content key
     * @return void
     */
    public function offsetUnset(mixed $offset): void
    {
        throw new LogicException('Elicitation responses are immutable.');
    }
}
