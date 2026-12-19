<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Skills;

use Crustum\Mcp\Server\Skill;

/**
 * Skill defined by a directory path.
 */
class DirectorySkill extends Skill
{
    /**
     * @param string $path Skill directory path
     */
    public function __construct(protected string $path)
    {
    }

    /**
     * @inheritDoc
     */
    public function path(): string
    {
        return $this->path;
    }
}
