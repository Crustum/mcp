<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Authorization;

/**
 * Default tool authorizer that allows every call.
 */
final class AllowAllToolAuthorizer implements ToolAuthorizerInterface
{
    /**
     * @inheritDoc
     */
    public function canCall(mixed $identity, string $tool): bool
    {
        return true;
    }
}
