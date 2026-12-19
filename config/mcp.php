<?php
declare(strict_types=1);

use Cake\Http\Middleware\BodyParserMiddleware;
use Crustum\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Crustum\Mcp\Server\Middleware\AuditRefusalMiddleware;
use Crustum\Mcp\Server\Middleware\CakeDcOAuthMiddleware;
use Crustum\Mcp\Server\Middleware\ReorderJsonAccept;
use Crustum\Mcp\Server\Middleware\TesseraOAuthMiddleware;
use Crustum\Mcp\Server\Middleware\ValidateMcpHeaders;
use Crustum\Mcp\Server\Middleware\ValidateOrigin;

/**
 * MCP Plugin Configuration
 *
 * Host applications copy settings into config/mcp.php and load via Configure::load('mcp').
 * HTTP MCP requests are handled by `ServerController`; protect individual servers with
 * optional aliases such as `tesseraOAuth` (`apply => false` until listed on a server).
 * Set `require_web_auth_middleware` to true in production to reject web servers with
 * an empty `middleware` list.
 *
 * Coexistence with another MCP stack in one application (for example Ignis next
 * to cakedc/cakephp-mcp): keep the defaults here untouched and load this plugin
 * with `['routes' => false, 'configKey' => 'Crustum/Mcp']`. Then copy this file to
 * `config/mcp_crustum.php` returning a `Crustum/Mcp` branch with the same shape.
 * Optional `command_prefix` / `bake_prefix` rename console commands
 * (defaults `mcp` / `mcp`, giving `mcp start` and `bake mcp_tool`).
 */
return [
    'Mcp' => [
        // 'command_prefix' => 'mcp',
        // 'bake_prefix' => 'mcp',
        'require_web_auth_middleware' => false,
        'Middleware' => [
            'bodyParser' => [
                'class' => BodyParserMiddleware::class,
            ],
            'validateOrigin' => [
                'class' => ValidateOrigin::class,
            ],
            'reorderJsonAccept' => [
                'class' => ReorderJsonAccept::class,
            ],
            'validateMcpHeaders' => [
                'class' => ValidateMcpHeaders::class,
            ],
            'wwwAuthenticate' => [
                'class' => AddWwwAuthenticateHeader::class,
            ],
            'auditRefusal' => [
                'class' => AuditRefusalMiddleware::class,
                'apply' => false,
            ],
            'tesseraOAuth' => [
                'class' => TesseraOAuthMiddleware::class,
                'apply' => false,
            ],
            'cakeDcOAuth' => [
                'class' => CakeDcOAuthMiddleware::class,
                'apply' => false,
            ],
        ],
        'Servers' => [
        ],
        'local' => [
        ],
        'base_url' => null,
        /**
         * Allowed request origins for MCP web routes.
         *
         * Requests carrying an `Origin` header that does not match the
         * application URL or one of these origins are rejected with a 403.
         * Loopback origins (`localhost`, `127.0.0.1`, `[::1]`) are always
         * allowed. An `"*"` entry allows every origin.
         */
        'allowed_origins' => [
        ],
        /**
         * These domains are the domains that OAuth clients are permitted to use
         * for redirect URIs. Use "*" to allow all, or use it in a host or path
         * like "https://*.example.com/*". Others raise validation errors.
         */
        'redirect_domains' => [
            '*',
            // 'https://example.com',
            // 'http://localhost',
        ],
        /**
         * Allowed Custom Schemes
         *
         * Native desktop OAuth clients like Cursor and VS Code use private-use URI
         * schemes (RFC 8252) for redirect callbacks instead of standard schemes
         * like HTTPS. Here, you may list which custom schemes you will allow.
         */
        'custom_schemes' => [
            // 'claude',
            // 'cursor',
            // 'vscode',
        ],
        /**
         * Authorization Server
         *
         * Here you may configure the OAuth authorization server issuer identifier
         * per RFC 8414. This value appears in your protected resource and auth
         * server metadata endpoints. When null, this defaults to `url('/')`.
        */
        'authorization_server' => null,
        /**
         * Stateless Clients
         *
         * When enabled, dynamically registered OAuth clients receive an encrypted
         * client ID and are stored only after a user approves them. Disable it
         * to store every registered client in the database straight away.
         */
        'stateless_clients' => true,
        /**
         * Here you may configure the per-tool authorizer shared by servers
         * without their own. Accepts an instance or class-string of
         * `ToolAuthorizerInterface`; null allows every call.
         */
        'authorization' => [
            'authorizer' => null,
            'trusted' => null,
        ],
        /**
         * Here you may configure the audit log of MCP calls. Auditing is
         * per server (`Server::$audit`) and per client (`Client::withAudit()`);
         * these are shared knob defaults, not an on/off switch.
         */
        'audit' => [
            'log' => true,
            'arguments' => true,
            'redact' => ['password', 'token', 'secret'],
            'maxLength' => 200,
            'client_identity' => null,
        ],
        /**
         * Here you may configure the limits enforced during tool search. The max
         * number of tool calls limits how many tools search requests can call
         * while the maximum output bytes value will limit the result sizes.
         */
        'tool_search' => [
            'max_tool_calls' => 10,
            'max_output_bytes' => 65_536,
        ],
        /**
         * Oauth Server configuration.
         *
         * `backend` selects the token issuer: `tessera` (default), `cakedc`
         * for `cakedc/cakephp-oauth-server`, or `custom` for a host-provided
         * issuer with existing clients. Null means auto-detect by installed
         * packages (Tessera preferred for BC).
         * `resource` is the CakeDC resource identifier for `cakedc` validation.
         * `scopes` lists the scopes advertised in OAuth metadata (Tessera
         * defaults to `[mcp:use]`, CakeDC defaults to resource scopes).
         * `required_scopes` lists the scopes a bearer token must carry for
         * MCP route middleware (defaults to `scopes`; set to `[]` to validate
         * the token only and enforce scopes per tool).
         */
        'oauth' => [
            'backend' => null,
            'resource' => null,
            'scopes' => null,
            'required_scopes' => null,
            'enabled' => true,
            'debug' => filter_var(env('MCP_DEBUG_OAUTH', false), FILTER_VALIDATE_BOOLEAN),
            'prefix' => 'oauth',
            'authorization_endpoint' => null,
            'token_endpoint' => null,
            'routes' => [
            ],
        ],
        /**
         * MCP Clients
         *
         * Here you may configure named MCP clients that connect to external MCP
         * servers. Every client may define a URL for the remote server, or a
         * command and arguments for local servers plus connection options.
         */
        'clients' => [
            'github' => [
                'url' => env('MCP_GITHUB_URL', 'https://api.githubcopilot.com/mcp/'),
                'token' => env('MCP_GITHUB_TOKEN'),
                'headers' => [
                    'X-MCP-Readonly' => 'true',
                ],
            ],

            'linear' => [
                'url' => env('MCP_LINEAR_URL', 'https://mcp.linear.app/mcp'),
                'token' => env('MCP_LINEAR_TOKEN'),
            ],

            'playwright' => [
                'command' => 'npx',
                'args' => ['-y', '@playwright/mcp@latest', '--headless'],
            ],
        ],
    ],
];
