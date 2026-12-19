<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Skills;

use Crustum\Mcp\Response;
use Crustum\Mcp\Server\Resource;
use Crustum\Mcp\Server\Skill;
use Symfony\Component\Mime\MimeTypes;

/**
 * MCP resource backed by a skill file.
 */
class SkillResource extends Resource
{
    /**
     * @param \Crustum\Mcp\Server\Skill $skill Owning skill
     * @param string $file File path relative to the skill directory
     * @param string $uri Resource URI
     * @param string $name Resource name
     * @param string $title Resource title
     * @param string $description Resource description
     */
    public function __construct(
        public readonly Skill $skill,
        public readonly string $file,
        string $uri,
        string $name,
        string $title,
        string $description,
    ) {
        $this->uri = $uri;
        $this->name = $name;
        $this->title = $title;
        $this->description = $description;
    }

    /**
     * @inheritDoc
     */
    public function mimeType(): string
    {
        return MimeTypes::getDefault()->getMimeTypes(pathinfo($this->file, PATHINFO_EXTENSION))[0] ?? 'application/octet-stream';
    }

    /**
     * Read the skill file.
     *
     * @return \Crustum\Mcp\Response
     */
    public function handle(): Response
    {
        $contents = $this->skill->read($this->file);

        return mb_check_encoding($contents, 'UTF-8') ? Response::text($contents) : Response::blob($contents);
    }
}
