<?php
declare(strict_types=1);

namespace Crustum\Mcp\Test\Fixtures;

use Crustum\Mcp\Server;
use Crustum\Mcp\Server\Audit\AuditSettings;
use Crustum\Mcp\Server\Authorization\ToolAuthorizerInterface;
use Crustum\Mcp\Server\Contracts\Transport;

/**
 * Test server with both a tool gate and audit enabled.
 */
class GatedAuditedServer extends Server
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

    /**
     * Create a gated, audited test server.
     *
     * @param \Crustum\Mcp\Server\Contracts\Transport $transport Server transport
     */
    public function __construct(Transport $transport)
    {
        $this->authorizer = new AllowListAuthorizer(['say-hi-tool']);

        parent::__construct($transport);
    }
}
