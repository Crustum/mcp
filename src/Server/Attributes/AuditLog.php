<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Attributes;

use Attribute;
use ReflectionClass;

/**
 * Per-tool audit control.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class AuditLog
{
    /**
     * @param bool $enabled Whether calls of this tool are audited (event + log line)
     * @param list<string> $redact Extra argument names redacted for this tool, merged over the configured list
     */
    public function __construct(
        public bool $enabled = true,
        public array $redact = [],
    ) {
    }

    /**
     * Read the attribute from a tool, prompt, or resource instance.
     *
     * @param object $primitive Tool, prompt, or resource instance
     * @return self|null
     */
    public static function for(object $primitive): ?self
    {
        $attributes = (new ReflectionClass($primitive))->getAttributes(self::class);

        if ($attributes === []) {
            return null;
        }

        return $attributes[0]->newInstance();
    }
}
