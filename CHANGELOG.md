# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.4.0]

### Added

- Multiple OAuth backends: `Mcp.oauth.backend` selects the token issuer
  (`tessera`, `cakedc` or `custom`, with `null` auto-detection by installed
  packages), and `Mcp.oauth.resource` selects the CakeDC resource identifier.
  `Mcp.oauth.scopes` lists the scopes advertised in OAuth metadata (defaults
  to `[mcp:use]`), and `Mcp.oauth.required_scopes` lists the scopes a bearer
  token must carry for MCP route middleware (defaults to the advertised
  scopes; set to `[]` to validate the token only and enforce scopes per
  tool). The backend seam (`OAuthBackendInterface`, `BackendFactory`,
  `TesseraBackend`, `CakeDcBackend`, `CustomBackend`, `IdentityAdapter`)
  keeps tools backend-agnostic via `$request->getIdentity()`; with a
  non-Tessera backend, scope seeding and Tessera route lookups are skipped.
  Dynamic client registration stays Tessera-only (answers `501` for
  `cakedc` and `custom`, clients are managed in the issuer's own storage)
  and metadata omits `registration_endpoint` when unsupported. The new
  `cakeDcOAuth` middleware alias validates via `CakeDC\OAuthServer` without
  a hard dependency, and `TesseraOAuthMiddleware` accepts an injected league
  `ResourceServer`, user loader, and required scopes, so hosts can validate
  third-party tokens without private issuer references inside the plugin.
- Package dependencies: `crustum/tessera` and `league/oauth2-server` moved
  from `require` to `suggest`; the `tesseraOAuth` middleware is only added
  when the Tessera backend (which provides the league resource server) or a
  custom issuer supplying its own is installed.
- Stateless dynamic client registration: the new `Mcp.stateless_clients`
  config (default `true`) makes public registrations return an encrypted
  client ID without storing a client row; the row is created only when a
  user approves the authorization. Falls back to stored registration when
  stateless clients are disabled, the repository customizes creation, the
  client model carries default scopes, creation listeners are registered,
  UUID clients are off, or the clients table has no `grant_types` column.
- Confidential dynamic client registration: requesting
  `client_secret_basic` or `client_secret_post` as the
  `token_endpoint_auth_method` registers a confidential client and returns
  its one-time `client_secret` with `Cache-Control: no-store`; missing,
  `none` or unsupported methods keep registering public clients, and a
  non-string method is rejected as invalid client metadata. Confidential
  registrations always store the client, even when stateless clients are
  available, and a stored client is removed again when the repository
  returns no plain secret.
- Wildcard redirect domains: `Mcp.redirect_domains` entries may contain
  `*` in the host or path (for example `https://*.example.com/*`). Host
  matching is case-insensitive, path and query match as wildcard patterns,
  dot-segment escapes (plain or percent-encoded) are rejected, and all
  other URL parts must match exactly.
- Hidden tools answered through searchable catalogs now use the exact
  not-found response of unknown tools, so `execute_tools` can no longer
  be probed to learn that a hidden tool exists.
- `prompts/get` validates required prompt arguments before calling the
  handler: a missing required argument (including an explicit `null`)
  answers `-32602` with the missing argument names.
- OAuth discovery resolves hosts even when an HTTPS proxy is configured,
  so endpoints resolving to private or internal addresses are still
  rejected instead of being smuggled through the proxy exemption.
- OAuth discovery accepts an authorization server issuer that differs
  from the advertised issuer by a single trailing slash; double slashes
  and different paths or hosts still reject.
- Server-side stateless input requests (elicitation): handlers can call
  `$request->ask()` for form input, `$request->remember()` for state that
  survives across rounds, and `$request->canAsk()` to check the declared
  client capability. Unanswered input is returned as an
  `input_required` result carrying the input requests (elicitation,
  sampling or roots, including several at once) and a sealed, expiring
  `requestState` bound to the server, method, target, arguments,
  principal and OAuth client; tampered, foreign or expired states are
  rejected with `-32602`, legacy clients are refused with a standard
  error naming the required protocol version, and unsupported methods
  are refused. Missing client capabilities answer `-32021` with the
  required capabilities. Accepted answers are validated against the
  requested schema (presence, strict JSON types, enum and const values,
  min/max, formats, enum array items) and undeclared content is dropped;
  responses expose `accepted()`/`declined()`/`cancelled()`, content
  access and `validate()`. Streamed handlers are supported, caching
  hints are omitted on input-required results, searchable catalog tools
  cannot ask (they see no elicitation/sampling/roots capabilities and
  fail with an input-not-supported result), and server test responses
  gained `assertInputRequired()`, `assertElicits()`, `respond()`,
  `decline()`, `cancel()` and `respondWith()` for round-trip tests.
- Per-tool authorization gate (opt-in, allow-all by default): servers may
  declare a `$authorizer` (instance or class-string of
  `ToolAuthorizerInterface`), falling back to the shared
  `Mcp.authorization.authorizer` config. The gate filters `tools/list`
  before pagination, answers denied `tools/call` exactly like unknown
  tools, and covers searchable catalog search and execution (denied names
  reuse the not-found shape). Nested dispatches inherit the outer identity,
  and local STDIO transports skip the gate unless `Mcp.authorization.trusted`
  is set to `false`.
- Audit log (opt-in, off by default) for both directions: servers opt in
  per class via `Server::auditSettings()`, clients via
  `Client::withAudit()` (named clients keep their name in the record).
  Each audited call dispatches `Mcp.audit` with a redacted, capped record
  and — when enabled — writes one line under the new `mcp_audit` scope,
  with a plugin-registered FileLog fallback. Outcomes distinguish `ok`,
  `tool_error`, `invalid`, `denied`, `error`, `unauthorized`, and
  `insufficient_scope`; gate denials stay indistinguishable on the wire.
  `#[AuditLog]` opts tools out or adds per-tool redaction, catalog bulk
  calls are recorded under the outer tool name, and the new
  `auditRefusal` middleware records refused calls before dispatch.

## [1.3.0]

### Added

- Origin validation for MCP web routes: the new `ValidateOrigin` middleware
  rejects requests carrying a disallowed `Origin` header with a 403
  (`-32600`). Allowed origins are the application URL (via `ServerUrl`) plus
  the new `Mcp.allowed_origins` config key; loopback origins (`localhost`,
  `127.0.0.1`, `[::1]`) are always allowed and `"*"` allows every origin.
  The middleware is registered as `validateOrigin` in `Mcp.Middleware`, so it
  covers POST routes as well as GET/DELETE `405` routes.
- `JsonRpcRequest::validate()` validates method parameters with a CakePHP
  validator and converts failures into `-32602` Invalid params responses
  carrying the request id.

### Fixed

- Header mismatch messages no longer leak raw bytes: header values that are
  not printable (invalid UTF-8, control characters) are rendered with the
  base64 sentinel encoding, and the legacy unsupported-version `requested`
  value is encoded the same way.
- The HTTP client transport no longer follows redirects: a `3xx` response
  resets the transport and throws `TransportException` instead of following
  the `Location` target (including on session termination).
- Malformed requests now return JSON-RPC errors instead of 500s: a body that
  is not a JSON object answers `-32600` Invalid Request, wrongly-typed method
  params (tool name, prompt name, resource URI, cursor, `per_page`, completion
  shapes) answer `-32602` Invalid params, and a result that cannot be JSON
  encoded is reported and answered with `-32603` (dropped silently for id-less
  streamed notifications).
- Unknown methods — including the legacy `initialize` and `ping` lifecycle
  methods on stateless (meta-carrying) requests — answer 404 method-not-found
  instead of being dispatched.
- Mirrored header values with surrounding whitespace are accepted, and a
  stateless request that sends a current protocol version header without
  protocol metadata answers `-32602` instead of falling through to version
  negotiation.
- `resources/read` failures include the requested `uri` in the error data
  when a non-empty URI was given.

## [1.2.0]

### Added

- MCP Apps can opt out of the sandbox domain: `Ui\AppMeta::withoutDomain()`
  leaves `ui.domain` out of `resolvedAppMeta()` (no auto-derived Claude domain
  is filled in), and the `AppMeta` attribute accepts `domain: false` for the
  same effect.
- Server test responses gained JSON assertions for structured content:
  `assertStructuredContentCount()`, `assertStructuredContentPath()` /
  `assertStructuredContentPaths()` (values, closures, or enums),
  `assertStructuredContentPathCanonicalizing()` /
  `assertStructuredContentPathsCanonicalizing()`,
  `assertExactStructuredContent()` / `assertSimilarStructuredContent()`,
  `assertStructuredContentFragment()` / `assertStructuredContentFragments()`,
  `assertStructuredContentMissing()` / `assertStructuredContentMissingExact()` /
  `assertStructuredContentMissingPath(s)`,
  `assertStructuredContentStructure()` /
  `assertExactStructuredContentStructure()`, and
  `assertStructuredContentIsArray()` / `assertStructuredContentIsObject()`.

### Fixed

- OAuth discovery now checks the resolved addresses of discovery hosts: metadata,
  token, and registration endpoints pointing at private, internal, or
  unresolvable hosts are rejected. Resolutions are cached per discovery,
  requests are pinned to the checked addresses, and a stored token endpoint is
  re-validated before the authorization code is exchanged. The browser-opened
  authorization endpoint itself stays exempt from resolution, and resolution is
  skipped behind an HTTP proxy except for local names.

## [1.1.0]

### Added

- Config-driven named MCP clients: `Mcp.clients` entries with a `url` (remote) or a
  `command` plus `args`/`env` (local) resolve through `ClientManager::build()` when
  no factory is registered, with `github`, `linear`, and `playwright` presets.
  Remote entries support `token`, `headers`, `oauth`, `timeout`, `cache`, and
  `protocol_version`; local entries support `timeout`, `cache`, and `env`.
- Per-client tool filtering: `Client::onlyTools()` / `exceptTools()` accept wildcard
  patterns, `Client::allowsTool()` gates `tools()` and `callTool()` (excluded calls
  throw), filters travel with serialization, and `Mcp.clients.*.tools.only` /
  `tools.except` apply them from config. `Client::local()` and stdio transports
  accept subprocess environment variables that round-trip through transport recipes.
- Tool payloads always carry the title inside `annotations.title` (a tool-declared
  `title` annotation wins).
- Browser OAuth flows verify that the resource advertises caller-supplied
  protected-resource metadata: the connect route probes the resource with a
  `ping` request (following up to five redirects, forwarding client headers
  except authorization and session headers) and rejects the flow when the
  resource does not answer `401`/`403` with a matching `resource_metadata`
  challenge. Direct token grants never probe.
- The OAuth consent template names the redirect target (`redirect_uri` query,
  falling back to the client's first registered URI).
- OAuth authorize and device pages send `X-Frame-Options: DENY` plus
  `frame-ancestors 'none'` via the global `AddAuthorizationFramingHeaders`
  middleware.

### Fixed

- Requests with a `null` id are rejected as invalid (`-32600`) instead of being
  silently treated as notifications.
- Authorization server metadata advertises `token_endpoint_auth_methods_supported`
  (`none`, `client_secret_basic`, `client_secret_post`).
- Legacy requests carrying an unknown `MCP-Protocol-Version` header are rejected
  with `-32022` (accepted versions: `2025-11-25`, `2025-06-18`, `2025-03-26`).
- The legacy `initialize` handshake answers `2025-03-26` clients with the
  requested version instead of offering `2025-11-25`.
- Dynamic client registration accepts at most 10 redirect URIs, each at most
  1024 characters long.
- OAuth endpoint requests are restricted to HTTP/HTTPS at the transport level
  and cap response bodies at 1 MiB.

### Changed

- MCP app examples check `result.isError` before reading tool output (quick start,
  polling, binary resources, and streamed results).
- The plugin manifest is a soft dependency: `crustum/plugin-manifest` moved to
  require-dev (kept as a suggestion) with the standalone `McpManifest`
  provider, and the plugin class no longer carries the manifest interface.

## [1.0.1]

### Added

- An opt-out for dynamic client registration: `Registrar::oauthRoutes()` accepts
  `$registration = false`, and the authorization server metadata only advertises
  `registration_endpoint` when a `mcp.oauth.register` route exists (custom prefixes
  and custom registration paths included).

## [1.0.0]

### Added

- MCP protocol revision `2026-07-28` support. `ProtocolVersion::LATEST` is
  `2026-07-28`; `ProtocolVersion::handshake()`, `serverSupported()`,
  `clientSupported()` (now including `2026-07-28`), `initializeSupported()`, and
  `preferredFrom()` describe the modern and legacy eras. New `Enums\ProtocolHandshake`
  (`Initialize` / `Discovery`), `Enums\MetaKey`, and `Enums\RequestHeader`.
- The `server/discover` method (`Server\Methods\Discover`, `Client\Methods\Discover`,
  `Client\Schema\DiscoverResult`), returning supported protocol versions,
  capabilities, and instructions.
- Legacy `initialize` handshake serving alongside the modern protocol: the new
  `Server\Methods\Initialize` handler answers with `2025-11-25` or `2025-06-18`,
  whichever the client requested (`2025-03-26` and `2024-11-05` clients are offered
  `2025-11-25`). Requests without the modern `_meta` protocol keys are treated as
  legacy and skip protocol metadata and MCP header validation.
- `resultType: complete` and the `io.modelcontextprotocol/serverInfo` metadata on
  every result.
- Caching hints on cacheable results (`server/discover`, `tools/list`, `prompts/list`,
  `resources/list`, `resources/templates/list`, `resources/read`): `Enums\CacheScope`,
  `Server\Attributes\Cacheable`, `Resource::cacheable()`, and per-method `cacheHints()`.
- Client-side response caching honoring server hints: `Client::withCache()` /
  `withoutCache()` with `Client\ResponseCache` respecting `ttlMs` and `cacheScope`.
- MCP Apps advertised through the `capabilities.extensions` member via
  `Enums\Extension`; the UI extension is declared automatically when an
  `AppResource` is registered.
- Mirrored tool parameters: an `x-mcp-header` annotation on a `tools/call` argument
  produces a `Mcp-Param-*` request header. New `Support\SchemaPath`,
  `Support\MirroredParameter`, `Support\MirroredParameterType`,
  `Support\MirroredParameters`, and `Exception\MirroredParameterException`.
- The MCP 2026-07-28 base64 `=?base64?...?=` sentinel for mirrored header values via
  `Transport\HeaderValue`.
- `Enums\ErrorCode` aligned with MCP 2026-07-28.
- `subscriptions/listen` acknowledgement: new `Server\Methods\Listen` answers with
  `notifications/subscriptions/acknowledged` carrying
  `io.modelcontextprotocol/subscriptionId`, then closes with an empty result.
- Searchable tool catalogs: a `ToolSearch::class => [...]` tool group expands into
  `search_tools` and `execute_tools` meta-tools (`Server\Tools\ToolSearch`,
  `Server\Tools\SearchTools`, `Server\Tools\ExecuteTools`); `Server\ToolInvoker`
  extracts tool invocation from `CallTool`. Limits via `Mcp.tool_search`
  (`max_tool_calls`, `max_output_bytes`).
- Client ID Metadata Documents preferred over dynamic registration: `OAuthClient`
  uses an HTTPS client metadata document URL as the `client_id` when the
  authorization server advertises `client_id_metadata_document_supported`; PKCE
  (`S256`) is now required. A public client metadata document route
  (`mcp.oauth.{client}.client-metadata`) is registered by
  `OAuthRouteRegistrar::register()` and served by `OAuthController::clientMetadata()`.
- OAuth DCR metadata: optional `logo_uri` / `client_uri` (HTTP(S) URLs) accepted by
  the registration validator; `persistClientMetadata()` persists RFC 7591 metadata
  when the Tessera clients table supports the columns (schema-aware, `[]` otherwise).
- OAuth challenges on authenticated MCP routes: the `AddWwwAuthenticateHeader`
  middleware adds `WWW-Authenticate` with the protected-resource metadata URL on 401
  responses.
- An opt-in Tessera consent template (`templates/Authorization/authorize.php`;
  enable via `Tessera::authorizationView('Mcp.Authorization/authorize')`).
- JSON-RPC notification params validation: `JsonRpcNotification::from()` rejects
  scalar or list params with `-32602` (mirrors the `JsonRpcRequest` guard).
- Server details on the client: `Client::discoverResult()`, `capabilities()`,
  `serverInfo()`, `instructions()`, `protocolVersion()`, and `withProtocolVersion()`
  for pinning a protocol era (the pinned version survives serialization). New
  `Client\Contracts\UsesProtocol`, `Client\Contracts\MirrorsParameters`,
  `Client\NegotiatedConnection`, and
  `Client\Exception\TransportException` / `TimeoutException`.
- `TestListResponse` with `assertRegistered()` / `assertNotRegistered()` for
  asserting server primitives; `PendingTestResponse::tools()`, `resources()`, and
  `prompts()` return paginated `TestListResponse` instances.
- A `Registrar::web('demo', ...)` registration snippet in the ignis MCP skill.
- The MCP conformance test suite: `ConformanceServer` for running the official
  `@modelcontextprotocol/conformance` runner against the CakePHP MCP server.
- Dot-path and matcher support in `Request::data()`: paths resolve via
  `Hash::get()`, `{n}` / `{s}` / `{*}` matchers via `Hash::extract()` (empty matches
  fall back to the default).
- An injectable output stream in `Server\Transport\StdioTransport` (STDOUT remains
  the default).

### Changed

- The server speaks `2026-07-28` by default: modern requests carry the protocol
  version and client capabilities in their own `params._meta`. Clients that still
  open with `initialize` keep working (see Added); `ping` is served again alongside
  `server/discover`.
- The client negotiates eras: `server/discover` is probed first with fallback to the
  legacy `initialize` handshake when refused, including discovery rejections with a
  server-defined error code in the `-32000..-32099` band or a null `id`.
- Mirrored MCP request headers (`MCP-Protocol-Version`, `Mcp-Method`, `Mcp-Name`) are
  validated over HTTP by the new `ValidateMcpHeaders` middleware; mismatches answer
  with HTTP 400 and the `-32020` code, and protocol errors map to their HTTP statuses
  (404 / 500 / 400).
- Unresolvable `resources/read` URIs return `-32602` instead of the retired `-32002`.
- `Client::callTool()` accepts a `Tool` instance and re-lists tools once on a
  `-32020` header mismatch. `Transport::send()` accepts extra request headers, while
  HTTP `send()` refuses custom `Mcp-*` overrides.
- `Schema\Implementation::from()` returns `null` on malformed payloads instead of
  throwing.
- Each HTTP POST and stdio line is processed on its own; no server session is
  established (see Removed).
- `Registrar::oauthRoutes()` registers well-known and DCR routes idempotently by
  checking named routes, so repeated calls are safe.
- `McpPlugin::bootstrap()` loads host `config/mcp.php` with plugin config fallback
  and wires the container through the `Application.buildContainer` event;
  `config/bootstrap.php` no longer loads config directly.
- The `mcp_server` Bake template generates `protected` `$tools` / `$resources` /
  `$prompts` with `@var` docblocks.
- The MCP Inspector launches with a modern-era config (`protocolEra: modern`) and
  prompts for route parameter values.
- MCP app iframe auto-resize measurement in the bundled SDK (temporary
  `max-content` height probe, `window.innerWidth` width).
- `config/mcp.php` documents the `redirect_domains`, `custom_schemes`,
  `authorization_server`, `tool_search`, and `oauth` options.
- OAuth redirect validation rejects userinfo (`user`/`password` parts) and matches
  loopback hosts by parsed host instead of URL prefix.
- `execute_tools` no longer duplicates `Response::structured()` data into the text
  block, so structured output is charged once against
  `tool_search.max_output_bytes`; direct `tools/call` output is unchanged. The JSON
  mirror is marked with the new `Server\Content\StructuredContentText` content type.
- OAuth issuer discovery tolerates a trailing slash on the issuer URL when building
  authorization server metadata candidates.
