<?php
declare(strict_types=1);

namespace Crustum\Mcp\Test\Fixtures;

use Crustum\Mcp\Server;
use Crustum\Mcp\Server\Contracts\Transport;

/**
 * Test server with a per-server tool authorizer.
 */
class GatedServer extends Server
{
    /**
     * @var array<int, class-string<\Crustum\Mcp\Server\Tool>>
     */
    protected array $tools = [
        SayHiTool::class,
        CurrentTimeTool::class,
    ];

    /**
     * Create a gated test server.
     *
     * @param \Crustum\Mcp\Server\Contracts\Transport $transport Server transport
     */
    public function __construct(Transport $transport)
    {
        $this->authorizer = new AllowListAuthorizer(['say-hi-tool']);

        parent::__construct($transport);
    }
}
