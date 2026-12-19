<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Authorization;

use Crustum\Mcp\Request;
use Crustum\Mcp\Server\ServerContext;
use Crustum\Mcp\Support\ContainerRegistry;
use Crustum\Mcp\Support\McpConfig;
use Crustum\Mcp\Support\McpContainerBindings;
use InvalidArgumentException;

/**
 * One place that answers whether the current caller may use a tool.
 *
 * The gate is opt-in: without a configured authorizer every call is allowed
 * and behavior is identical to no gate. Trusted dispatches (local STDIO by
 * default) skip the authorizer.
 */
final class ToolGate
{
    /**
     * @param \Crustum\Mcp\Server\Authorization\ToolAuthorizerInterface $authorizer Authorizer
     * @param mixed $identity MCP request identity
     * @param bool $trusted Whether to skip the authorizer
     */
    public function __construct(
        private readonly ToolAuthorizerInterface $authorizer,
        private readonly mixed $identity,
        private readonly bool $trusted = false,
    ) {
    }

    /**
     * Determine whether a tool may be listed or called.
     *
     * @param string $tool Tool name
     * @return bool
     */
    public function allows(string $tool): bool
    {
        if ($this->trusted) {
            return true;
        }

        return $this->authorizer->canCall($this->identity, $tool);
    }

    /**
     * Build a gate for a method handler dispatch.
     *
     * Identity comes from the container-bound MCP request (the same identity
     * tools read), never from the HTTP request directly.
     *
     * @param \Crustum\Mcp\Server\ServerContext $context Server runtime context
     * @return self
     */
    public static function forContext(ServerContext $context): self
    {
        return new self($context->authorizer, self::containerIdentity(), $context->trusted);
    }

    /**
     * Build a gate for an explicit MCP request (catalog meta-tools).
     *
     * @param \Crustum\Mcp\Server\Authorization\ToolAuthorizerInterface $authorizer Authorizer
     * @param \Crustum\Mcp\Request $request MCP request
     * @param bool $trusted Whether to skip the authorizer
     * @return self
     */
    public static function forRequest(ToolAuthorizerInterface $authorizer, Request $request, bool $trusted = false): self
    {
        return new self($authorizer, $request->getIdentity(), $trusted);
    }

    /**
     * Resolve the authorizer for a server.
     *
     * Precedence: explicit value (instance or class-string, container-resolved
     * when possible), shared `Mcp.authorization.authorizer` config, allow-all.
     * Unknown class-strings fail closed.
     *
     * @param mixed $configured Server-level authorizer value
     * @return \Crustum\Mcp\Server\Authorization\ToolAuthorizerInterface
     */
    public static function resolveAuthorizer(mixed $configured): ToolAuthorizerInterface
    {
        if ($configured === null && McpConfig::check('authorization.authorizer')) {
            $configured = McpConfig::read('authorization.authorizer');
        }

        if ($configured === null) {
            return new AllowAllToolAuthorizer();
        }

        if ($configured instanceof ToolAuthorizerInterface) {
            return $configured;
        }

        if (is_string($configured) && $configured !== '' && class_exists($configured)) {
            $container = ContainerRegistry::getInstance();

            $authorizer = $container->has($configured) ? $container->get($configured) : new $configured();

            if ($authorizer instanceof ToolAuthorizerInterface) {
                return $authorizer;
            }
        }

        throw new InvalidArgumentException('MCP tool authorizer must be an instance or class-string of ' . ToolAuthorizerInterface::class . '.');
    }

    /**
     * Read the identity from the container-bound MCP request.
     *
     * Shared by the gate and the audit recorder so both see the same caller.
     *
     * @return mixed
     */
    public static function containerIdentity(): mixed
    {
        $container = ContainerRegistry::getInstance();

        if (!$container->has(McpContainerBindings::REQUEST)) {
            return null;
        }

        $request = $container->get(McpContainerBindings::REQUEST);

        return $request instanceof Request ? $request->getIdentity() : null;
    }
}
