<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Methods;

use Cake\Validation\Validator;
use Crustum\Mcp\Enums\ErrorCode;
use Crustum\Mcp\Exception\JsonRpcException;
use Crustum\Mcp\Server\Audit\AuditRecorder;
use Crustum\Mcp\Server\Authorization\ToolGate;
use Crustum\Mcp\Server\Contracts\Errable;
use Crustum\Mcp\Server\Contracts\Method;
use Crustum\Mcp\Server\ServerContext;
use Crustum\Mcp\Server\Tool;
use Crustum\Mcp\Server\ToolInvoker;
use Crustum\Mcp\Support\MirroredParameters;
use Crustum\Mcp\Transport\HeaderValue;
use Crustum\Mcp\Transport\JsonRpcRequest;
use Crustum\Mcp\Transport\JsonRpcResponse;
use Generator;
use Throwable;

/**
 * MCP tools/call method handler.
 */
class CallTool implements Errable, Method
{
    /**
     * @inheritDoc
     */
    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $recorder = AuditRecorder::forHandler($context, 'tools/call', $request);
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

            if (is_null($request->get('name'))) {
                throw new JsonRpcException(
                    'Missing [name] parameter.',
                    -32602,
                    $request->id,
                );
            }

            $tool = $context->tools()->filter(
                fn(Tool $tool): bool => $tool->name() === $request->params['name'],
            )->first();

            if ($tool === null) {
                throw new JsonRpcException(
                    "Tool [{$request->params['name']}] not found.",
                    -32602,
                    $request->id,
                );
            }

            if (!ToolGate::forContext($context)->allows($tool->name())) {
                $recorder?->record($name, 'denied', $arguments);
                $recorded = true;

                throw new JsonRpcException(
                    "Tool [{$request->params['name']}] not found.",
                    -32602,
                    $request->id,
                );
            }

            $recorder = AuditRecorder::forPrimitive($recorder, $tool);

            if ($context->headers !== null) {
                $this->validateMirroredHeaders($tool, $request, $context->headers);
            }

            $response = (new ToolInvoker())->invoke($tool, $request);

            if ($response instanceof Generator) {
                $recorded = true;

                return AuditRecorder::wrapStream($recorder, $name, $arguments, $response);
            }

            $result = $response->toArray()['result'] ?? [];
            $isError = $result['isError'] ?? false;
            $recorder?->record(
                $name,
                $isError ? 'tool_error' : 'ok',
                $arguments,
                $isError ? AuditRecorder::firstText($result['content'] ?? null) : null,
            );
            $recorded = true;

            return $response;
        } catch (JsonRpcException $exception) {
            if (!$recorded) {
                $recorder?->record(
                    $name,
                    $exception->getCode() === -32602 ? 'invalid' : 'error',
                    $arguments,
                    $exception->getMessage(),
                );
            }

            throw $exception;
        } catch (Throwable $throwable) {
            if (!$recorded) {
                $recorder?->record($name, 'error', $arguments, $throwable->getMessage());
            }

            throw $throwable;
        }
    }

    /**
     * Validate mirrored parameter headers against the tool call arguments.
     *
     * @param \Crustum\Mcp\Server\Tool $tool Tool under test
     * @param \Crustum\Mcp\Transport\JsonRpcRequest $request JSON-RPC request
     * @param array<string, string> $headers Incoming HTTP headers mapped by name
     * @return void
     * @throws \Crustum\Mcp\Exception\JsonRpcException
     */
    protected function validateMirroredHeaders(Tool $tool, JsonRpcRequest $request, array $headers): void
    {
        $lowered = [];

        foreach ($headers as $name => $value) {
            $lowered[strtolower($name)] = $value;
        }

        $arguments = $request->get('arguments');
        $arguments = is_array($arguments) ? $arguments : [];

        foreach (MirroredParameters::fromSchema($tool->toArray()['inputSchema'] ?? [])->all() as $parameter) {
            $header = trim((string)($lowered[strtolower($parameter->header())] ?? ''), " \t");
            $value = $parameter->raw($arguments);

            $mismatch = match (true) {
                $value === null && $header === '' => null,
                $value === null => "The [{$parameter->header()}] header is present but the request body has no [{$parameter->path}] argument.",
                $header === '' => "The [{$parameter->header()}] header is required.",
                !HeaderValue::isSafe($header) => "The [{$parameter->header()}] header value contains invalid characters.",
                $parameter->stringify($value) === null => "The [{$parameter->path}] argument is not a valid [{$parameter->type->value}].",
                !$parameter->matches($header, $value) => "The [{$parameter->header()}] header value does not match the request body value at [{$parameter->path}].",
                default => null,
            };

            if ($mismatch !== null) {
                throw new JsonRpcException("Header mismatch: {$mismatch}", ErrorCode::HEADER_MISMATCH->value, $request->id);
            }
        }
    }
}
