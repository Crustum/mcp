<?php
declare(strict_types=1);

namespace Crustum\Mcp\Test\Fixtures;

use Crustum\Mcp\Request;
use Crustum\Mcp\Response;
use Crustum\Mcp\Server\Tool;

/**
 * Test tool that echoes the request identity.
 */
class IdentityEchoTool extends Tool
{
    /**
     * @var string
     */
    protected string $name = 'identity-echo';

    /**
     * @inheritDoc
     */
    public function handle(Request $request): Response
    {
        return Response::text('identity:' . var_export($request->getIdentity(), true));
    }
}
