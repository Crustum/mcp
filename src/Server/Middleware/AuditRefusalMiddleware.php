<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Middleware;

use Crustum\Mcp\Server;
use Crustum\Mcp\Server\Audit\AuditRecorder;
use Crustum\Mcp\Server\Audit\AuditSettings;
use Crustum\Mcp\Server\Registrar;
use Crustum\Mcp\Server\WebServerRegistration;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Records MCP calls refused by authentication before dispatch.
 *
 * List on audited servers after body parsing and before auth middleware.
 * Only 401/403 responses are recorded; everything else passes through
 * untouched.
 */
class AuditRefusalMiddleware implements MiddlewareInterface
{
    /**
     * @inheritDoc
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        $status = $response->getStatusCode();

        if ($status !== 401 && $status !== 403) {
            return $response;
        }

        $body = $request->getParsedBody();

        if (!is_array($body) || !isset($body['method']) || !is_string($body['method'])) {
            return $response;
        }

        $recorder = AuditRecorder::forMethod(
            $this->settings($request),
            'in',
            $body['method'],
            null,
            $body['id'] ?? null,
        );

        if (!$recorder instanceof AuditRecorder) {
            return $response;
        }

        $params = isset($body['params']) && is_array($body['params']) ? $body['params'] : [];
        $name = $params['name'] ?? $params['uri'] ?? '?';
        $arguments = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : [];

        $recorder->record(
            is_string($name) ? $name : '?',
            $status === 401 ? 'unauthorized' : 'insufficient_scope',
            $arguments,
        );

        return $response;
    }

    /**
     * Resolve effective audit settings for the matched server route.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request HTTP request
     * @return \Crustum\Mcp\Server\Audit\AuditSettings|null
     */
    protected function settings(ServerRequestInterface $request): ?AuditSettings
    {
        $serverUri = $request->getAttribute('params')['serverUri'] ?? null;

        if (!is_string($serverUri) || $serverUri === '') {
            return null;
        }

        $registration = Registrar::getInstance()->getWebServer($serverUri);

        if (!$registration instanceof WebServerRegistration) {
            return null;
        }

        return Server::auditSettingsFor($registration->serverClass);
    }
}
