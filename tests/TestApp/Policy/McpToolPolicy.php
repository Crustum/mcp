<?php
declare(strict_types=1);

namespace TestApp\Policy;

use ArrayAccess;
use TestApp\Auth\McpTool;

/**
 * Test policy for MCP tools.
 *
 * Admins may call every tool; editors only the listed ones.
 */
final class McpToolPolicy
{
    /**
     * @param mixed $identity Identity data (array or `ArrayAccess` with a `role` key)
     * @param \TestApp\Auth\McpTool $resource Tool call resource
     * @return bool
     */
    public function canCall(mixed $identity, McpTool $resource): bool
    {
        $role = null;

        if (is_array($identity)) {
            $role = $identity['role'] ?? null;
        } elseif ($identity instanceof ArrayAccess && isset($identity['role'])) {
            $role = $identity['role'];
        }

        if ($role === 'admin') {
            return true;
        }

        if ($role === 'editor') {
            return $resource->name === 'say-hi-tool';
        }

        return false;
    }
}
