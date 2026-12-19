<?php
declare(strict_types=1);

namespace TestApp\Auth;

use Authorization\AuthorizationService;
use Authorization\AuthorizationServiceInterface;
use Authorization\IdentityDecorator;
use Authorization\IdentityInterface;
use Authorization\Policy\MapResolver;
use Crustum\Mcp\Server\Authorization\ToolAuthorizerInterface;
use TestApp\Policy\McpToolPolicy;

/**
 * Test MCP tool authorizer backed by `cakephp/authorization`.
 *
 * Shows the documented composition: the MCP plugin owns the gate call site,
 * the host owns identities, resources, and policies.
 */
final class AuthorizationToolAuthorizer implements ToolAuthorizerInterface
{
    /**
     * @var \Authorization\AuthorizationServiceInterface|null
     */
    private static ?AuthorizationServiceInterface $service = null;

    /**
     * @inheritDoc
     */
    public function canCall(mixed $identity, string $tool): bool
    {
        if (!$identity instanceof IdentityInterface) {
            return false;
        }

        return self::service()->can($identity, 'call', new McpTool($tool));
    }

    /**
     * Wrap raw identity data in an authorization-aware identity.
     *
     * @param array<string, mixed> $data Identity data (for example `['id' => 7, 'role' => 'editor']`)
     * @return \Authorization\IdentityInterface
     */
    public static function identity(array $data): IdentityInterface
    {
        return new IdentityDecorator(self::service(), $data);
    }

    /**
     * Shared authorization service for tests.
     *
     * @return \Authorization\AuthorizationServiceInterface
     */
    public static function service(): AuthorizationServiceInterface
    {
        return self::$service ??= new AuthorizationService(
            new MapResolver([McpTool::class => new McpToolPolicy()]),
        );
    }
}
