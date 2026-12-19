<?php
declare(strict_types=1);

namespace Crustum\Mcp\Test\Fixtures;

use Crustum\Mcp\Server\Skill;
use Crustum\Mcp\Support\McpConfig;

class HouseStyleSkill extends Skill
{
    public function path(): string
    {
        return __DIR__ . '/Skills/house-style';
    }

    public function shouldRegister(): bool
    {
        return (bool)McpConfig::read('testing.house_style', true);
    }
}
