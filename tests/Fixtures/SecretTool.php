<?php
declare(strict_types=1);

namespace Crustum\Mcp\Test\Fixtures;

use Crustum\JsonSchema\Contracts\JsonSchema;
use Crustum\Mcp\Request;
use Crustum\Mcp\Response;
use Crustum\Mcp\Server\Attributes\AuditLog;
use Crustum\Mcp\Server\Tool;

/**
 * Test tool with per-tool audit redaction.
 */
#[AuditLog(redact: ['password'])]
class SecretTool extends Tool
{
    /**
     * @var string
     */
    protected string $name = 'secret-tool';

    /**
     * @inheritDoc
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'login' => $schema->string(),
            'password' => $schema->string(),
        ];
    }

    /**
     * @inheritDoc
     */
    public function handle(Request $request): Response
    {
        return Response::text('login:' . $request->get('login'));
    }
}
