<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Middleware;

use Cake\Core\Configure;
use Cake\Http\Response;
use CakeDC\OAuth\Server\Token\ValidationFailure;
use CakeDC\OAuthServer\Identity\OAuthIdentity;
use CakeDC\OAuthServer\OAuthServer;
use Crustum\Mcp\Event\McpRequestBuildingEvent;
use Crustum\Mcp\Server\OAuth\BackendFactory;
use Crustum\Mcp\Server\Registrar;
use Crustum\Mcp\Support\McpConfig;
use Crustum\Mcp\Support\OAuthDebugLog;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Protects MCP HTTP routes with CakeDC OAuth bearer tokens.
 *
 * Validates tokens via `CakeDC\OAuthServer\OAuthServer::server()`
 * without a hard dependency. Returns JSON 401/403 so
 * `AddWwwAuthenticateHeader` can annotate the response. Attaches the
 * validated token and identity on `mcp.oauth.identity` and `identity`.
 * Wire `applyIdentity` on `Mcp.RequestBuilding` in bootstrap.
 */
final class CakeDcOAuthMiddleware implements MiddlewareInterface
{
    /**
     * Request attribute that stores the validated CakeDC token.
     *
     * @var string
     */
    public const TOKEN_ATTRIBUTE = 'mcp.oauth.token';

    /**
     * Request attribute that stores the OAuth user.
     *
     * @var string
     */
    public const IDENTITY_ATTRIBUTE = 'mcp.oauth.identity';

    /**
     * @param string|null $resource Resource identifier, defaults to `Mcp.oauth.resource`
     * @param array<int, mixed>|null $requiredScopes Required token scopes
     * @param (callable(mixed): mixed|null)|null $userResolver Optional identity mapper
     */
    public function __construct(
        protected ?string $resource = null,
        protected ?array $requiredScopes = null,
        protected $userResolver = null,
    ) {
    }

    /**
     * Copy `mcp.oauth.identity` (or Cake `identity`) onto the MCP request.
     *
     * @param \Crustum\Mcp\Event\McpRequestBuildingEvent $event Request building event
     * @return void
     */
    public static function applyIdentity(McpRequestBuildingEvent $event): void
    {
        $httpRequest = $event->getServerRequest();
        if (!$httpRequest instanceof ServerRequestInterface) {
            return;
        }

        $identity = $httpRequest->getAttribute(self::IDENTITY_ATTRIBUTE)
            ?? $httpRequest->getAttribute('identity');
        if ($identity !== null) {
            $event->getMcpRequest()->setIdentity($identity);
        }
    }

    /**
     * @inheritDoc
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            if (!class_exists(OAuthServer::class)) {
                return $this->jsonError(500, 'OAuth support (CakeDC) is not installed.');
            }

            $token = $this->bearerToken($request);
            if ($token === null || $token === '') {
                return $this->jsonError(401, 'unauthenticated');
            }

            $resource = $this->resolveResource();
            if ($resource === null || $resource === '') {
                OAuthDebugLog::error('CakeDC MCP middleware has no resource configured.');

                return $this->jsonError(401, 'unauthenticated');
            }

            $validated = $this->validateToken($token, $resource);
            if ($validated === null) {
                return $this->jsonError(401, 'unauthenticated');
            }

            $missing = [];
            foreach ($this->requiredScopes() as $scope) {
                if (!$this->tokenHasScope($validated, $scope)) {
                    $missing[] = $scope;
                }
            }

            if ($missing !== []) {
                $scope = (string)$missing[0];

                return $this->jsonError(403, 'Token is missing required scope ' . $scope);
            }

            $identity = $this->resolveIdentity($validated);
            $request = $request->withAttribute(self::TOKEN_ATTRIBUTE, $validated);

            if ($identity !== null) {
                $request = $request
                    ->withAttribute(self::IDENTITY_ATTRIBUTE, $identity)
                    ->withAttribute('identity', $identity);
            }

            return $handler->handle($request);
        } catch (Throwable $throwable) {
            OAuthDebugLog::error($throwable->getMessage(), [
                'exception' => $throwable,
            ]);

            return $this->jsonError(401, 'unauthenticated');
        }
    }

    /**
     * Resolve the resource identifier for validation.
     *
     * @return string|null
     */
    protected function resolveResource(): ?string
    {
        if (is_string($this->resource) && $this->resource !== '') {
            return $this->resource;
        }

        $configured = McpConfig::read('oauth.resource');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $default = Configure::read('OAuthServer.resources');
        if (is_array($default) && $default !== []) {
            $first = array_key_first($default);

            return is_string($first) ? $first : null;
        }

        return null;
    }

    /**
     * Validate a bearer token against the configured resource.
     *
     * Uses string class names so the CakeDC package stays optional.
     *
     * @param string $token Bearer token
     * @param string $resource Resource identifier
     * @return mixed Validated token or null
     */
    protected function validateToken(string $token, string $resource): mixed
    {
        $serverClass = OAuthServer::class;
        $server = $serverClass::server();
        $validator = $server->tokenValidator();
        $result = $validator->validate($token, $resource);

        if (method_exists($result, 'hasScope')) {
            return $result;
        }

        $failureClass = ValidationFailure::class;
        if (class_exists($failureClass) && $result instanceof $failureClass) {
            OAuthDebugLog::warning($result->description);

            return null;
        }

        return null;
    }

    /**
     * Resolve the identity for a validated token.
     *
     * @param mixed $validated Validated token
     * @return mixed
     */
    protected function resolveIdentity(mixed $validated): mixed
    {
        if (is_callable($this->userResolver)) {
            return ($this->userResolver)($validated);
        }

        if (is_object($validated) && method_exists($validated, 'getOwner')) {
            return $validated->getOwner();
        }

        if (is_object($validated) && isset($validated->owner)) {
            return $validated->owner;
        }

        $identityClass = OAuthIdentity::class;
        if (class_exists($identityClass)) {
            return new $identityClass($validated);
        }

        return null;
    }

    /**
     * Check whether a validated token has a scope.
     *
     * @param mixed $validated Validated token
     * @param string $scope Scope name
     * @return bool
     */
    protected function tokenHasScope(mixed $validated, string $scope): bool
    {
        if (is_object($validated) && method_exists($validated, 'hasScope')) {
            return (bool)$validated->hasScope($scope);
        }

        if (is_object($validated) && isset($validated->scopes) && is_array($validated->scopes)) {
            return in_array($scope, $validated->scopes, true);
        }

        return false;
    }

    /**
     * Required token scopes.
     *
     * @return list<string>
     */
    protected function requiredScopes(): array
    {
        if (is_array($this->requiredScopes)) {
            return array_values(array_unique(array_filter(
                $this->requiredScopes,
                static fn(mixed $scope): bool => is_string($scope) && $scope !== '',
            )));
        }

        return BackendFactory::make(Registrar::BACKEND_CAKEDC)->requiredScopes();
    }

    /**
     * Extract the bearer token from the request.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request Request
     * @return string|null
     */
    protected function bearerToken(ServerRequestInterface $request): ?string
    {
        $header = $request->getHeaderLine('Authorization');
        if ($header === '') {
            return null;
        }

        if (preg_match('/^Bearer\s+(.+)$/i', trim($header), $matches) !== 1) {
            return null;
        }

        $token = trim((string)$matches[1]);

        return $token === '' ? null : $token;
    }

    /**
     * Build a JSON error response for MCP clients.
     *
     * @param int $status HTTP status
     * @param string $message Error message
     * @return \Cake\Http\Response
     */
    protected function jsonError(int $status, string $message): Response
    {
        $error = 'unauthenticated';
        if ($status === 403) {
            $error = 'invalid_scope';
        } elseif ($status === 500) {
            $error = 'server_error';
        }

        return (new Response())
            ->withStatus($status)
            ->withType('application/json')
            ->withStringBody(json_encode([
                'error' => $error,
                'message' => $message,
            ], JSON_THROW_ON_ERROR));
    }
}
