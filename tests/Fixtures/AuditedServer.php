<?php
declare(strict_types=1);

namespace Crustum\Mcp\Test\Fixtures;

use Crustum\Mcp\Server;
use Crustum\Mcp\Server\Audit\AuditSettings;

/**
 * Test server with auditing enabled for tool calls.
 */
class AuditedServer extends Server
{
    /**
     * @var array<int, class-string<\Crustum\Mcp\Server\Tool>>
     */
    protected array $tools = [
        SayHiTool::class,
        CurrentTimeTool::class,
    ];

    /**
     * @inheritDoc
     */
    public static function auditSettings(): ?AuditSettings
    {
        return new AuditSettings();
    }
}
