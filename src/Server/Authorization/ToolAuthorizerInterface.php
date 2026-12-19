<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Authorization;

/**
 * Per-tool authorization contract.
 *
 * Implementations decide whether an MCP identity may call a tool by name.
 * Hosts wire their own rules (role checks, `can()` calls, RBAC tables);
 * the plugin only guarantees the call site and the default allow-all.
 */
interface ToolAuthorizerInterface
{
    /**
     * Determine whether an identity may call a tool.
     *
     * @param mixed $identity MCP request identity (`Request::getIdentity()`)
     * @param string $tool Tool name
     * @return bool
     */
    public function canCall(mixed $identity, string $tool): bool;
}
