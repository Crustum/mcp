<?php
declare(strict_types=1);

namespace Crustum\Mcp\Test\Fixtures;

use Crustum\Mcp\Server\Authorization\ToolAuthorizerInterface;

/**
 * Test authorizer that allows only listed tool names.
 */
final class AllowListAuthorizer implements ToolAuthorizerInterface
{
    /**
     * Last identity seen by the authorizer.
     *
     * @var mixed
     */
    public mixed $lastIdentity = null;

    /**
     * @param list<string> $allowed Allowed tool names
     */
    public function __construct(
        private readonly array $allowed = [],
    ) {
    }

    /**
     * @inheritDoc
     */
    public function canCall(mixed $identity, string $tool): bool
    {
        $this->lastIdentity = $identity;

        return in_array($tool, $this->allowed, true);
    }
}
