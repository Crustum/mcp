<?php
declare(strict_types=1);

namespace Crustum\Mcp\Test\Fixtures;

use Crustum\Mcp\Server;
use Crustum\Mcp\Server\Authorization\ToolAuthorizerInterface;
use TestApp\Auth\AuthorizationToolAuthorizer;

/**
 * Test server gated by the `cakephp/authorization` authorizer.
 */
class AuthorizedServer extends Server
{
    /**
     * @var \Crustum\Mcp\Server\Authorization\ToolAuthorizerInterface|string|null
     */
    protected ToolAuthorizerInterface|string|null $authorizer = AuthorizationToolAuthorizer::class;

    /**
     * @var array<int, class-string<\Crustum\Mcp\Server\Tool>>
     */
    protected array $tools = [
        SayHiTool::class,
        CurrentTimeTool::class,
    ];
}
