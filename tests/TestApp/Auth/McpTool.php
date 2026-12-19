<?php
declare(strict_types=1);

namespace TestApp\Auth;

/**
 * Authorization resource identifying one MCP tool call.
 *
 * `cakephp/authorization` resolves policies per resource class, so a tiny
 * value object lets host policies rule tools by name without touching
 * the MCP plugin.
 */
final class McpTool
{
    /**
     * @param string $name MCP tool name
     */
    public function __construct(
        public readonly string $name,
    ) {
    }
}
