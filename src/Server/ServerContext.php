<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server;

use Cake\Collection\Collection;
use Cake\Log\Log;
use Crustum\Mcp\Schema\Implementation;
use Crustum\Mcp\Server\Audit\AuditSettings;
use Crustum\Mcp\Server\Authorization\AllowAllToolAuthorizer;
use Crustum\Mcp\Server\Authorization\ToolAuthorizerInterface;
use Crustum\Mcp\Server\Contracts\HasUriTemplate;
use Crustum\Mcp\Server\Skills\DirectorySkill;
use Crustum\Mcp\Server\Skills\SkillResource;
use Crustum\Mcp\Server\Tools\ToolSearch;
use Crustum\Mcp\Support\ContainerRegistry;
use InvalidArgumentException;

/**
 * MCP server runtime context for JSON-RPC method handlers.
 */
class ServerContext
{
    /**
     * Resolved skills cache.
     *
     * @var \Cake\Collection\Collection<int, \Crustum\Mcp\Server\Skill>|null
     */
    private ?Collection $resolvedSkills = null;

    /**
     * @param array<int, string> $supportedProtocolVersions Supported MCP protocol versions
     * @param array<string, mixed> $serverCapabilities Registered server capabilities
     * @param \Crustum\Mcp\Schema\Implementation $implementation Server implementation metadata
     * @param string $instructions Server instructions
     * @param int $maxPaginationLength Maximum pagination page size
     * @param int $defaultPaginationLength Default pagination page size
     * @param array<int|string, \Crustum\Mcp\Server\Tool|string|array<int, \Crustum\Mcp\Server\Tool|string>> $tools Registered tools
     * @param array<int, \Crustum\Mcp\Server\Resource|string> $resources Registered resources
     * @param array<int, \Crustum\Mcp\Server\Prompt|string> $prompts Registered prompts
     * @param \Crustum\Mcp\Server\Authorization\ToolAuthorizerInterface $authorizer Per-tool authorizer
     * @param bool $trusted Whether dispatches skip the tool gate
     * @param \Crustum\Mcp\Server\Audit\AuditSettings|null $audit Effective audit settings (null disables)
     * @param array<string, string>|null $headers Incoming HTTP headers mapped by name (null off HTTP)
     * @param array<int, \Crustum\Mcp\Server\Skill|class-string<\Crustum\Mcp\Server\Skill>|string> $skills Registered skills
     */
    public function __construct(
        public array $supportedProtocolVersions,
        public array $serverCapabilities,
        public Implementation $implementation,
        public string $instructions,
        public int $maxPaginationLength,
        public int $defaultPaginationLength,
        protected array $tools,
        protected array $resources,
        protected array $prompts,
        public ToolAuthorizerInterface $authorizer = new AllowAllToolAuthorizer(),
        public bool $trusted = false,
        public ?AuditSettings $audit = null,
        public ?array $headers = null,
        protected array $skills = [],
    ) {
    }

    /**
     * Get registered tools eligible for listing.
     *
     * @return \Cake\Collection\Collection<int, \Crustum\Mcp\Server\Tool>
     */
    public function tools(): Collection
    {
        $configuredTools = [];

        foreach ($this->tools as $key => $tool) {
            if ($key !== ToolSearch::class) {
                if (is_array($tool)) {
                    throw new InvalidArgumentException('Tool groups must use ToolSearch::class as their key.');
                }

                $configuredTools[] = $tool;

                continue;
            }

            if (!is_array($tool)) {
                throw new InvalidArgumentException('The ToolSearch::class entry must contain an array of tools.');
            }

            $catalog = new ToolSearch($tool);
            $catalog->setAuthorization($this->authorizer, $this->trusted);
            $configuredTools[] = $catalog;
        }

        $hasToolSearch = false;

        foreach ($configuredTools as $tool) {
            if ($tool instanceof ToolSearch) {
                $hasToolSearch = true;

                break;
            }
        }

        /** @var list<\Crustum\Mcp\Server\Tool|\Crustum\Mcp\Server\Tools\SearchTools|\Crustum\Mcp\Server\Tools\ExecuteTools|string> $expanded */
        $expanded = [];

        foreach ($configuredTools as $tool) {
            if ($tool instanceof ToolSearch) {
                foreach ($tool->tools() as $searchTool) {
                    $expanded[] = $searchTool;
                }

                continue;
            }

            $expanded[] = $tool;
        }

        $resolved = $this->resolveTools(new Collection($expanded));

        if ($hasToolSearch) {
            $seen = [];

            foreach ($resolved as $tool) {
                $name = $tool->name();

                if (isset($seen[$name])) {
                    throw new InvalidArgumentException("Duplicate server tool name [{$name}].");
                }

                $seen[$name] = true;
            }
        }

        return $resolved;
    }

    /**
     * Get registered static resources eligible for listing.
     *
     * @return \Cake\Collection\Collection<int, \Crustum\Mcp\Server\Resource>
     */
    public function resources(): Collection
    {
        $resources = new Collection($this->resources);

        return $this->resolveResources(
            $resources->filter(fn(Resource|string $resource): bool => !$this->isResourceTemplate($resource)),
        );
    }

    /**
     * Get registered resource templates eligible for listing.
     *
     * @return \Cake\Collection\Collection<int, \Crustum\Mcp\Server\Contracts\HasUriTemplate&\Crustum\Mcp\Server\Resource>
     */
    public function resourceTemplates(): Collection
    {
        $resources = new Collection($this->resources);

        return $this->resolveResourceTemplates(
            $resources->filter(fn(Resource|string $resource): bool => $this->isResourceTemplate($resource)),
        );
    }

    /**
     * Get registered prompts eligible for listing.
     *
     * @return \Cake\Collection\Collection<int, \Crustum\Mcp\Server\Prompt>
     */
    public function prompts(): Collection
    {
        return $this->resolvePrompts(new Collection($this->prompts));
    }

    /**
     * Get registered skills eligible for listing.
     *
     * @return \Cake\Collection\Collection<int, \Crustum\Mcp\Server\Skill>
     */
    public function skills(): Collection
    {
        return $this->resolvedSkills ??= $this->resolveSkills();
    }

    /**
     * Find the skill resource for a URI across all registered skills.
     *
     * @param string $uri Resource URI
     * @return \Crustum\Mcp\Server\Skills\SkillResource|null
     */
    public function skillResource(string $uri): ?SkillResource
    {
        foreach ($this->skills() as $skill) {
            $resource = $skill->resourceFor($uri);

            if ($resource instanceof SkillResource) {
                return $resource;
            }
        }

        return null;
    }

    /**
     * Resolve the effective page size for a list request.
     *
     * @param int|null $requestedPerPage Requested page size
     * @return int
     */
    public function perPage(?int $requestedPerPage = null): int
    {
        return min($requestedPerPage ?? $this->defaultPaginationLength, $this->maxPaginationLength);
    }

    /**
     * Determine whether the server advertises a capability.
     *
     * @param string $capability Capability name
     * @return bool
     */
    public function hasCapability(string $capability): bool
    {
        return array_key_exists($capability, $this->serverCapabilities);
    }

    /**
     * Resolve tool class names to instances and filter registration eligibility.
     *
     * @param \Cake\Collection\Collection<int<0, max>, \Crustum\Mcp\Server\Tool|string> $tools Tool collection
     * @return \Cake\Collection\Collection<int, \Crustum\Mcp\Server\Tool>
     */
    private function resolveTools(Collection $tools): Collection
    {
        return $tools
            ->map(function (Tool|string $tool): Tool {
                if (!is_string($tool)) {
                    return $tool;
                }

                /** @var \Crustum\Mcp\Server\Tool $resolved */
                $resolved = ContainerRegistry::make($tool);

                return $resolved;
            })
            ->filter(fn(Tool $tool): bool => $tool->eligibleForRegistration());
    }

    /**
     * Resolve resource class names to instances and filter registration eligibility.
     *
     * @param \Cake\Collection\Collection<int, \Crustum\Mcp\Server\Resource|string> $resources Resource collection
     * @return \Cake\Collection\Collection<int, \Crustum\Mcp\Server\Resource>
     */
    private function resolveResources(Collection $resources): Collection
    {
        return $resources
            ->map(function (Resource|string $resource): Resource {
                if (!is_string($resource)) {
                    return $resource;
                }

                /** @var \Crustum\Mcp\Server\Resource $resolved */
                $resolved = ContainerRegistry::make($resource);

                return $resolved;
            })
            ->filter(fn(Resource $resource): bool => $resource->eligibleForRegistration());
    }

    /**
     * Resolve resource template class names to instances and filter registration eligibility.
     *
     * @param \Cake\Collection\Collection<int, \Crustum\Mcp\Server\Resource|string> $resources Resource collection
     * @return \Cake\Collection\Collection<int, \Crustum\Mcp\Server\Contracts\HasUriTemplate&\Crustum\Mcp\Server\Resource>
     */
    private function resolveResourceTemplates(Collection $resources): Collection
    {
        return $resources
            ->map(function (Resource|string $resource): Resource {
                if (!is_string($resource)) {
                    return $resource;
                }

                /** @var \Crustum\Mcp\Server\Resource $resolved */
                $resolved = ContainerRegistry::make($resource);

                return $resolved;
            })
            ->filter(fn(Resource $resource): bool => $resource instanceof HasUriTemplate && $resource->eligibleForRegistration());
    }

    /**
     * Resolve prompt class names to instances and filter registration eligibility.
     *
     * @param \Cake\Collection\Collection<int, \Crustum\Mcp\Server\Prompt|string> $prompts Prompt collection
     * @return \Cake\Collection\Collection<int, \Crustum\Mcp\Server\Prompt>
     */
    private function resolvePrompts(Collection $prompts): Collection
    {
        return $prompts
            ->map(function (Prompt|string $prompt): Prompt {
                if (!is_string($prompt)) {
                    return $prompt;
                }

                /** @var \Crustum\Mcp\Server\Prompt $resolved */
                $resolved = ContainerRegistry::make($prompt);

                return $resolved;
            })
            ->filter(fn(Prompt $prompt): bool => $prompt->eligibleForRegistration());
    }

    /**
     * Determine whether a resource entry represents a URI template.
     *
     * @param \Crustum\Mcp\Server\Resource|string $resource Resource instance or class name
     * @return bool
     */
    private function isResourceTemplate(Resource|string $resource): bool
    {
        return $resource instanceof HasUriTemplate
            || (is_string($resource) && is_subclass_of($resource, HasUriTemplate::class));
    }

    /**
     * Resolve skill entries to instances and filter registration eligibility.
     *
     * Invalid skills are reported and skipped so they never affect other resources.
     *
     * @return \Cake\Collection\Collection<int, \Crustum\Mcp\Server\Skill>
     */
    private function resolveSkills(): Collection
    {
        /** @var \Cake\Collection\Collection<int, \Crustum\Mcp\Server\Skill> $skills */
        $skills = (new Collection($this->skills))
            ->map(function (Skill|string $skill): Skill {
                if ($skill instanceof Skill) {
                    return clone $skill;
                }

                if (is_subclass_of($skill, Skill::class)) {
                    /** @var \Crustum\Mcp\Server\Skill $resolved */
                    $resolved = ContainerRegistry::make($skill);

                    return $resolved;
                }

                return new DirectorySkill($skill);
            })
            ->filter(fn(Skill $skill): bool => $skill->eligibleForRegistration());

        $resolved = [];

        foreach ($skills as $skill) {
            try {
                $skill->files();
                $uri = $skill->uri();

                if (array_key_exists($uri, $resolved)) {
                    throw new InvalidArgumentException("The skill URI [{$uri}] is already registered.");
                }

                $resolved[$uri] = $skill;
            } catch (InvalidArgumentException $invalidArgumentException) {
                Log::error($invalidArgumentException->getMessage(), ['exception' => $invalidArgumentException]);
            }
        }

        return (new Collection($resolved))->values();
    }
}
