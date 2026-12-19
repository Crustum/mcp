<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Content;

use Crustum\Mcp\Server\Contracts\Content;
use Crustum\Mcp\Server\Prompt;
use Crustum\Mcp\Server\Resource;
use Crustum\Mcp\Server\Tool;
use Crustum\Mcp\Server\Trait\HasMetaTrait;
use InvalidArgumentException;

/**
 * MCP embedded resource content value object.
 */
class EmbeddedResource implements Content
{
    use HasMetaTrait;

    /**
     * @param array<string, mixed> $resource Embedded resource contents
     * @param array<string, mixed> $annotations Resource annotations
     */
    public function __construct(
        protected array $resource,
        protected array $annotations = [],
    ) {
        if (!is_string($resource['uri'] ?? null)) {
            throw new InvalidArgumentException('Embedded resource contents require a [uri].');
        }

        if (array_key_exists('text', $resource) === array_key_exists('blob', $resource)) {
            throw new InvalidArgumentException('Embedded resource contents require either [text] or [blob], but not both.');
        }
    }

    /**
     * Convert the content to a tool response payload.
     *
     * @param \Crustum\Mcp\Server\Tool $tool Tool instance
     * @return array<string, mixed>
     */
    public function toTool(Tool $tool): array
    {
        return $this->toArray();
    }

    /**
     * Convert the content to a prompt response payload.
     *
     * @param \Crustum\Mcp\Server\Prompt $prompt Prompt instance
     * @return array<string, mixed>
     */
    public function toPrompt(Prompt $prompt): array
    {
        return $this->toArray();
    }

    /**
     * Convert the content to a resource response payload.
     *
     * @param \Crustum\Mcp\Server\Resource $resource Resource instance
     * @return array<string, mixed>
     */
    public function toResource(Resource $resource): array
    {
        throw new InvalidArgumentException(
            'EmbeddedResource content may not be used in resources.',
        );
    }

    /**
     * Render the content as a string.
     *
     * @return string
     */
    public function __toString(): string
    {
        return (string)($this->resource['text'] ?? $this->resource['uri']);
    }

    /**
     * Convert the content to an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'type' => 'resource',
            'resource' => $this->resource,
        ];

        if ($this->annotations !== []) {
            $data['annotations'] = $this->annotations;
        }

        return $this->mergeMeta($data);
    }
}
