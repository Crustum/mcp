<?php
declare(strict_types=1);

use Boundwize\StructArmed\Architecture;

return Architecture::define()
    // Shared is resolved first (first-match wins), so classes shared by the
    // client and the server are pulled out of the server folders here.
    // Files and namespaces stay in place to keep the upstream sync intact.
    ->layerPattern('Shared', [
        '/^Crustum\\\\Mcp\\\\Server\\\\Audit\\\\(AuditSettings|AuditWriter|AuditLogger|AuditRecorder)$/',
        '/^Crustum\\\\Mcp\\\\Server\\\\Attributes\\\\AuditLog$/',
        '/^Crustum\\\\Mcp\\\\Server\\\\Elicitations\\\\ElicitResponse$/',
        '/^Crustum\\\\Mcp\\\\Server\\\\McpRequestBuilder$/',
    ])
    ->layerPattern('Plugin', '/^Crustum\\\\Mcp\\\\McpPlugin$/')
    ->layerPattern('Controller', '/^Crustum\\\\Mcp\\\\Controller\\\\.*$/')
    ->layerPattern('Command', '/^Crustum\\\\Mcp\\\\Command\\\\.*$/')
    ->layerPattern('Server', '/^Crustum\\\\Mcp\\\\(Server|Response|ResponseFactory)(\\\\.*)?$/')
    ->layerPattern('Client', [
        '/^Crustum\\\\Mcp\\\\Client(\\\\.*)?$/',
        '/^Crustum\\\\Mcp\\\\WebClient$/',
    ])
    ->layerPattern('Foundation', [
        '/^Crustum\\\\Mcp\\\\Request$/',
        '/^Crustum\\\\Mcp\\\\(Contracts|Enums|Event|Exception|Schema|Support|Trait|Transport)(\\\\.*)?$/',
    ])
    ->layerPattern('Tessera', '/^Crustum\\\\Tessera\\\\.*$/')
    ->layerPattern('PluginManifest', '/^Crustum\\\\PluginManifest\\\\.*$/')
    ->layerPattern('JsonSchema', '/^Crustum\\\\JsonSchema\\\\.*$/')
    ->ruleset([
        'Plugin' => ['Command', 'Server', 'Client', 'Foundation', 'Shared', 'Tessera', 'PluginManifest'],
        'Controller' => ['Server', 'Client', 'Foundation', 'Tessera'],
        'Command' => ['Server', 'Foundation'],
        'Server' => ['Client', 'Foundation', 'Shared', 'Tessera', 'JsonSchema'],
        'Client' => ['Foundation', 'Shared'],
        'Foundation' => ['Shared', 'JsonSchema'],
        'Shared' => ['Foundation', 'Server'],
    ])
    // The client cache honours the server caching hints constant only.
    ->skipClassViolation('Crustum\\Mcp\\Client\\ResponseCache', 'Crustum\\Mcp\\Server')
    ->skipClassViolation('Crustum\\Mcp\\Event\\SessionInitializedEvent', 'Crustum\\Mcp\\Server');
