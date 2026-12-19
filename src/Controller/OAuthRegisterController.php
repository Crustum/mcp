<?php
declare(strict_types=1);

namespace Crustum\Mcp\Controller;

use Cake\Http\Response;
use Cake\ORM\Behavior\TimestampBehavior;
use Cake\ORM\Table;
use Cake\Validation\Validator;
use Closure;
use Crustum\Mcp\Server\Registrar;
use Crustum\Mcp\Support\ContainerRegistry;
use Crustum\Mcp\Support\McpConfig;
use Crustum\Mcp\Support\OAuthDebugLog;
use Crustum\Mcp\Support\Str;
use Crustum\Tessera\ClientRepository;
use Crustum\Tessera\Model\Entity\Client;
use Crustum\Tessera\Tessera;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use RuntimeException;
use Throwable;

/**
 * Dynamic OAuth client registration endpoint for MCP (RFC 7591).
 */
class OAuthRegisterController extends AppController
{
    /**
     * Register a new OAuth client for a third-party MCP application.
     *
     * Dynamic registration mints Tessera clients, so it is only available
     * with the `tessera` backend. CakeDC owns DCR itself, custom issuers
     * manage clients in their own storage.
     *
     * @return \Cake\Http\Response
     */
    public function register(): Response
    {
        $backend = Registrar::oauthBackend();
        if ($backend === Registrar::BACKEND_CAKEDC) {
            return $this->json([
                'error' => 'server_error',
                'error_description' => 'Dynamic client registration is owned by CakeDC. Manage clients with bin/cake oauth client add.',
            ], 501);
        }

        if ($backend !== Registrar::BACKEND_TESSERA) {
            return $this->json([
                'error' => 'server_error',
                'error_description' => 'Dynamic client registration is only available with the tessera backend.',
            ], 501);
        }

        $data = (array)$this->request->getData();
        $validator = $this->createValidator();
        $errors = $validator->validate($data);

        if ($errors !== []) {
            $redirectError = $this->firstRedirectUriError($data, $errors);

            return $this->json([
                'error' => $redirectError !== '' ? 'invalid_redirect_uri' : 'invalid_client_metadata',
                'error_description' => $redirectError !== '' ? $redirectError : $this->firstErrorMessage($errors),
            ], 400);
        }

        if (!class_exists(ClientRepository::class)) {
            return $this->json([
                'error' => 'server_error',
                'error_description' => 'OAuth support (Tessera) is not installed.',
            ], 500);
        }

        $clients = $this->clientRepository();
        $redirectUris = array_values(array_map(strval(...), (array)($data['redirect_uris'] ?? [])));

        $requestedMethod = $data['token_endpoint_auth_method'] ?? null;
        $authMethod = in_array($requestedMethod, ['client_secret_basic', 'client_secret_post'], true)
            ? $requestedMethod
            : 'none';
        $confidential = $authMethod !== 'none';

        try {
            $statelessClient = $confidential ? null : $this->statelessClientModel($clients);

            if ($statelessClient instanceof Client) {
                return $this->registerStatelessClient($clients, $statelessClient, $data, $redirectUris);
            }

            $client = $clients->createAuthorizationCodeGrantClient(
                name: $this->resolveClientName($data),
                redirectUris: $redirectUris,
                confidential: $confidential,
                enableDeviceFlow: false,
            );

            $secret = $client->get('plainSecret');

            if ($confidential && (!is_string($secret) || $secret === '')) {
                Tessera::clientsTable()->delete($client);

                throw new RuntimeException('The client repository did not return a plain client secret.');
            }

            $this->grantMcpScope($client);

            $metadata = $this->persistClientMetadata($client, $data);
        } catch (Throwable $throwable) {
            OAuthDebugLog::error($throwable->getMessage(), ['exception' => $throwable]);

            return $this->json([
                'error' => 'server_error',
                'error_description' => 'The client could not be registered.',
            ], 500);
        }

        return $this->json([
            'client_id' => (string)$client->id,
            'grant_types' => $client->grant_types,
            'response_types' => ['code'],
            'redirect_uris' => $client->redirect_uris,
            'scope' => Registrar::OAUTH_SCOPE,
            'token_endpoint_auth_method' => $authMethod,
            ...($confidential ? ['client_secret' => $secret, 'client_secret_expires_at' => 0] : []),
            ...$metadata,
        ], 201)->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Resolve the client model when stateless registration is available.
     *
     * @param mixed $clients Client repository
     * @return \Crustum\Tessera\Model\Entity\Client|null
     */
    protected function statelessClientModel(mixed $clients): ?Client
    {
        if (
            !(bool)McpConfig::read('stateless_clients', true)
            || !is_object($clients)
            || !method_exists($clients, 'createStatelessAuthorizationCodeGrantClient')
            || $this->customizesClientCreation($clients)
            || !class_exists(Tessera::class)
            || !Tessera::$clientUuids
        ) {
            return null;
        }

        $client = Tessera::client();
        $schema = Tessera::clientsTable()->getSchema();
        $scopesColumn = $schema->getColumn('scopes');

        if (
            !in_array('grant_types', $schema->columns(), true)
            || $this->hasDefaultClientScopes($client, $scopesColumn['default'] ?? null)
            || $this->hasClientCreationListeners()
        ) {
            return null;
        }

        return $client;
    }

    /**
     * Register a client without storing it.
     *
     * @param \Crustum\Tessera\ClientRepository $clients Client repository
     * @param \Crustum\Tessera\Model\Entity\Client $client Client model instance
     * @param array<string, mixed> $validated Validated registration payload
     * @param list<string> $redirectUris Normalized redirect URIs
     * @return \Cake\Http\Response
     */
    protected function registerStatelessClient(ClientRepository $clients, Client $client, array $validated, array $redirectUris): Response
    {
        $supported = $this->supportedMetadataColumns($client);
        $metadata = array_filter(array_intersect_key($validated, array_flip($supported)));

        $clientId = $clients->createStatelessAuthorizationCodeGrantClient(
            $this->resolveClientName($validated),
            $redirectUris,
            $metadata,
        );

        foreach (array_keys($metadata) as $field) {
            $client->setAccess($field, true);
        }

        $entity = Tessera::clientsTable()->patchEntity($client, $metadata);
        $responseMetadata = array_filter(array_intersect_key($entity->toArray(), array_flip($supported)));

        return $this->json([
            'client_id' => $clientId,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'redirect_uris' => $redirectUris,
            'scope' => Registrar::OAUTH_SCOPE,
            'token_endpoint_auth_method' => 'none',
            ...$responseMetadata,
        ], 201);
    }

    /**
     * Whether the repository customizes client creation.
     *
     * @param object|string $clients Client repository instance or class name
     * @return bool
     */
    protected function customizesClientCreation(object|string $clients): bool
    {
        foreach (['createAuthorizationCodeGrantClient', 'create'] as $method) {
            if (!method_exists($clients, $method)) {
                continue;
            }

            if ((new ReflectionMethod($clients, $method))->class !== ClientRepository::class) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether clients carry default scopes a stateless client would lose.
     *
     * @param \Crustum\Tessera\Model\Entity\Client $client Client model instance
     * @param mixed $default Scopes column default
     * @return bool
     */
    protected function hasDefaultClientScopes(Client $client, mixed $default): bool
    {
        if ($client->get('scopes') !== null) {
            return true;
        }

        if (!is_string($default)) {
            return false;
        }

        $value = strtolower(trim($default, " \t\n\r()"));
        $separator = strpos($value, '::');

        if ($separator !== false) {
            $value = substr($value, 0, $separator);
        }

        return !in_array($value, ['', 'null'], true);
    }

    /**
     * Whether the clients table has custom creation listeners.
     *
     * @return bool
     */
    protected function hasClientCreationListeners(): bool
    {
        $table = Tessera::clientsTable();
        $manager = $table->getEventManager();

        foreach (['Model.beforeSave', 'Model.afterSave'] as $event) {
            foreach ($manager->listeners($event) as $listener) {
                if (!$this->isDefaultClientListener($listener, $table)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a table listener is one of the clients table defaults.
     *
     * @param mixed $listener Event listener
     * @param \Cake\ORM\Table $table Clients table
     * @return bool
     */
    protected function isDefaultClientListener(mixed $listener, Table $table): bool
    {
        if (is_array($listener) && isset($listener['callable'])) {
            $listener = $listener['callable'];
        }

        if ($listener === $table || $listener instanceof TimestampBehavior) {
            return true;
        }

        if (is_array($listener) && isset($listener[0])) {
            return $listener[0] === $table || $listener[0] instanceof TimestampBehavior;
        }

        if ($listener instanceof Closure) {
            $scope = (new ReflectionFunction($listener))->getClosureScopeClass();

            return $scope instanceof ReflectionClass && (
                $scope->name === TimestampBehavior::class
                || is_a($scope->name, Table::class, true)
            );
        }

        if (is_string($listener) && str_contains($listener, '::')) {
            $class = substr($listener, 0, strpos($listener, '::'));

            return $class === TimestampBehavior::class || is_a($class, Table::class, true);
        }

        return false;
    }

    /**
     * Persist the advertised MCP scope when the client is scope-restricted.
     *
     * @param mixed $client Created OAuth client
     * @return void
     */
    protected function grantMcpScope(mixed $client): void
    {
        if (!$client instanceof Client) {
            return;
        }

        $table = Tessera::clientsTable();
        $fresh = $table->get($client->id);
        $merged = Registrar::scopesWithMcp($fresh->get('scopes'));

        if ($merged === null) {
            return;
        }

        $current = $fresh->get('scopes');
        if (is_array($current) && $current === $merged) {
            return;
        }

        $fresh->set('scopes', $merged);
        $table->saveOrFail($fresh);
    }

    /**
     * Persist RFC 7591 client metadata when the clients table supports the columns.
     *
     * @param mixed $client Created OAuth client
     * @param array<string, mixed> $validated Validated registration payload
     * @return array<string, mixed>
     */
    protected function persistClientMetadata(mixed $client, array $validated): array
    {
        if (!$client instanceof Client) {
            return [];
        }

        $table = Tessera::clientsTable();
        $supported = $this->supportedMetadataColumns($client);

        if ($supported === []) {
            return [];
        }

        $metadata = array_filter(array_intersect_key($validated, array_flip($supported)));

        if ($metadata !== []) {
            $entity = $table->get($client->id);

            foreach (array_keys($metadata) as $field) {
                $entity->setAccess($field, true);
            }

            $entity = $table->patchEntity($entity, $metadata);
            $table->saveOrFail($entity);
        }

        $fresh = $table->get($client->id);

        return array_filter(array_intersect_key($fresh->toArray(), array_flip($supported)));
    }

    /**
     * Metadata columns the clients table supports.
     *
     * @param \Crustum\Tessera\Model\Entity\Client $client Client model instance
     * @return list<string>
     */
    protected function supportedMetadataColumns(Client $client): array
    {
        return array_values(array_intersect(
            ['logo_uri', 'client_uri'],
            Tessera::clientsTable()->getSchema()->columns(),
        ));
    }

    /**
     * Resolve the client name, falling back to the redirect host or a default.
     *
     * @param array<string, mixed> $data Validated registration payload
     * @return string
     */
    protected function resolveClientName(array $data): string
    {
        if (isset($data['client_name']) && is_string($data['client_name']) && $data['client_name'] !== '') {
            return $data['client_name'];
        }

        if (isset($data['name']) && is_string($data['name']) && $data['name'] !== '') {
            return $data['name'];
        }

        $redirectUris = array_values((array)($data['redirect_uris'] ?? []));
        $firstRedirect = (string)($redirectUris[0] ?? '');
        $host = parse_url($firstRedirect, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : 'MCP Client';
    }

    /**
     * Build the registration request validator.
     *
     * @return \Cake\Validation\Validator
     */
    protected function createValidator(): Validator
    {
        $validator = new Validator();
        $validator
            ->allowEmptyString('client_name')
            ->scalar('client_name')
            ->lengthBetween('client_name', [1, 255])
            ->allowEmptyString('name')
            ->scalar('name')
            ->lengthBetween('name', [1, 255])
            ->requirePresence('redirect_uris')
            ->notEmptyArray('redirect_uris')
            ->add('redirect_uris', 'maxRedirectUris', [
                'rule' => static fn(mixed $value): bool => !is_array($value) || count($value) <= 10,
                'message' => 'redirect_uris must contain no more than 10 URIs.',
            ])
            ->add('redirect_uris', 'validRedirectUris', [
                'rule' => function (mixed $value, array $context): bool|string {
                    if (!is_array($value) || $value === []) {
                        return false;
                    }

                    foreach ($value as $uri) {
                        if (!is_string($uri)) {
                            return 'redirect_uris is not a valid URL.';
                        }

                        $result = $this->validateRedirectUri($uri);
                        if ($result !== true) {
                            return $result;
                        }
                    }

                    return true;
                },
            ]);

        $validator
            ->allowEmptyString('token_endpoint_auth_method')
            ->scalar('token_endpoint_auth_method');

        foreach (['logo_uri', 'client_uri'] as $field) {
            $validator
                ->allowEmptyString($field)
                ->scalar($field)
                ->maxLength($field, 2048)
                ->add($field, 'httpUrl', [
                    'rule' => static function (mixed $value): bool {
                        if ($value === null || $value === '') {
                            return true;
                        }

                        if (!is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
                            return false;
                        }

                        $scheme = strtolower((string)parse_url($value, PHP_URL_SCHEME));

                        return $scheme === 'http' || $scheme === 'https';
                    },
                    'message' => 'The provided value must be an http(s) URL.',
                ]);
        }

        return $validator;
    }

    /**
     * Validate a single redirect URI against MCP allow-lists.
     *
     * @param string $value Redirect URI
     * @param string $attribute Attribute name used in error messages
     * @return string|true
     */
    protected function validateRedirectUri(string $value, string $attribute = 'redirect_uris'): true|string
    {
        if (strlen($value) > 1024) {
            return "{$attribute} is not a valid URL.";
        }

        if (!$this->isValidRedirectUri($value)) {
            return "{$attribute} is not a valid URL.";
        }

        $scheme = parse_url($value, PHP_URL_SCHEME);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return true;
        }

        $domains = McpConfig::read('redirect_domains', []);
        if (is_array($domains) && in_array('*', $domains, true)) {
            return true;
        }

        if ($this->hasLocalhostDomain() && $this->isLocalhostUrl($value)) {
            return true;
        }

        if ($this->matchesRedirectDomain($value)) {
            return true;
        }

        return "{$attribute} is not a permitted redirect domain.";
    }

    /**
     * Whether the redirect URI has a valid scheme and structure.
     *
     * @param string $value Redirect URI
     * @return bool
     */
    protected function isValidRedirectUri(string $value): bool
    {
        $scheme = parse_url($value, PHP_URL_SCHEME);

        if (!is_string($scheme) || $scheme === '') {
            return false;
        }

        if (parse_url($value, PHP_URL_USER) !== null || parse_url($value, PHP_URL_PASS) !== null) {
            return false;
        }

        if (in_array($scheme, ['http', 'https'], true)) {
            return filter_var($value, FILTER_VALIDATE_URL) !== false;
        }

        $allowedSchemes = McpConfig::read('custom_schemes', []);
        if (!is_array($allowedSchemes)) {
            return false;
        }

        $host = parse_url($value, PHP_URL_HOST);

        return in_array($scheme, $allowedSchemes, true) && is_string($host) && $host !== '';
    }

    /**
     * Whether the URL targets localhost.
     *
     * @param string $url Redirect URL
     * @return bool
     */
    protected function isLocalhostUrl(string $url): bool
    {
        $parts = parse_url($url);

        if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'http' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return in_array($parts['host'] ?? null, ['localhost', '127.0.0.1', '[::1]'], true);
    }

    /**
     * Normalize allowed redirect domain prefixes.
     *
     * @return list<string>
     */
    protected function allowedDomains(): array
    {
        $allowedDomains = McpConfig::read('redirect_domains', []);
        if (!is_array($allowedDomains)) {
            return [];
        }

        $normalized = [];
        foreach ($allowedDomains as $domain) {
            if (!is_string($domain)) {
                continue;
            }

            if ($domain === '') {
                continue;
            }

            $normalized[] = str_contains($domain, '*') || str_ends_with($domain, '/') ? $domain : "{$domain}/";
        }

        return $normalized;
    }

    /**
     * Whether the redirect URI matches an allowed domain or wildcard pattern.
     *
     * @param string $value Redirect URI
     * @return bool
     */
    protected function matchesRedirectDomain(string $value): bool
    {
        $redirect = parse_url($value);

        if (!is_array($redirect)) {
            return false;
        }

        foreach ($this->allowedDomains() as $domain) {
            if (!str_contains($domain, '*')) {
                if (str_starts_with($value, $domain)) {
                    return true;
                }

                continue;
            }

            $pattern = parse_url($domain);

            if (!is_array($pattern) || !isset($pattern['host'], $redirect['host'])) {
                continue;
            }

            $path = $redirect['path'] ?? '';

            $rest = ['host' => true, 'path' => true, 'query' => true];

            if (
                Str::is($pattern['host'], $redirect['host'], ignoreCase: true)
                && Str::is($pattern['path'] ?? '*', $path)
                && Str::is($pattern['query'] ?? '*', $redirect['query'] ?? '')
                && preg_match('#(^|[/\\\\])\.\.?([/\\\\]|$)#', rawurldecode($path)) === 0
                && array_diff_key($pattern, $rest) === array_diff_key($redirect, $rest)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether localhost is an allowed redirect domain.
     *
     * @return bool
     */
    protected function hasLocalhostDomain(): bool
    {
        $domains = McpConfig::read('redirect_domains', []);
        if (!is_array($domains)) {
            return false;
        }

        foreach ($domains as $domain) {
            if (!is_string($domain)) {
                continue;
            }

            $host = $domain;
            if (str_contains($domain, '://')) {
                $host = (string)(parse_url($domain, PHP_URL_HOST) ?: '');
            }

            $host = rtrim($host, '/');
            if (in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve the Tessera client repository from the container.
     *
     * @return \Crustum\Tessera\ClientRepository
     */
    protected function clientRepository(): ClientRepository
    {
        $container = ContainerRegistry::getInstance();

        if ($container->has(ClientRepository::class)) {
            $repository = $container->get(ClientRepository::class);
            if ($repository instanceof ClientRepository) {
                return $repository;
            }
        }

        return new ClientRepository();
    }

    /**
     * Whether validation errors mention redirect URIs.
     *
     * @param array<string, mixed> $errors Validator errors
     * @return bool
     */
    protected function hasRedirectUriError(array $errors): bool
    {
        return array_any(array_keys($errors), fn(string $key): bool => str_starts_with($key, 'redirect_uris'));
    }

    /**
     * Resolve the redirect error message, preferring per-item messages.
     *
     * @param array<string, mixed> $data Registration payload
     * @param array<string, mixed> $errors Validator errors
     * @return string
     */
    protected function firstRedirectUriError(array $data, array $errors): string
    {
        $itemErrors = $this->redirectUriItemErrors($data);

        if ($itemErrors !== []) {
            return reset($itemErrors);
        }

        return $this->firstRedirectUriMessage($errors);
    }

    /**
     * Validate each redirect URI item, keyed per item (`redirect_uris.0 …`).
     *
     * @param array<string, mixed> $data Registration payload
     * @return array<string, string>
     */
    protected function redirectUriItemErrors(array $data): array
    {
        $uris = $data['redirect_uris'] ?? null;

        if (!is_array($uris)) {
            return [];
        }

        $itemErrors = [];

        foreach (array_values($uris) as $index => $uri) {
            $attribute = "redirect_uris.{$index}";

            if (!is_string($uri)) {
                $itemErrors[$attribute] = "{$attribute} is not a valid URL.";

                continue;
            }

            $result = $this->validateRedirectUri($uri, $attribute);

            if ($result !== true) {
                $itemErrors[$attribute] = $result;
            }
        }

        return $itemErrors;
    }

    /**
     * Extract the first validator message for redirect URI fields.
     *
     * @param array<string, mixed> $errors Validator errors
     * @return string
     */
    protected function firstRedirectUriMessage(array $errors): string
    {
        foreach ($errors as $field => $fieldErrors) {
            if (!str_starts_with($field, 'redirect_uris')) {
                continue;
            }

            if (is_string($fieldErrors)) {
                return $fieldErrors;
            }

            if (is_array($fieldErrors)) {
                foreach ($fieldErrors as $message) {
                    if (is_string($message)) {
                        return $message;
                    }
                }
            }
        }

        return '';
    }

    /**
     * Extract the first validation error message.
     *
     * @param array<string, mixed> $errors Validator errors
     * @return string
     */
    protected function firstErrorMessage(array $errors): string
    {
        foreach ($errors as $fieldErrors) {
            if (is_string($fieldErrors)) {
                return $fieldErrors;
            }

            if (is_array($fieldErrors)) {
                foreach ($fieldErrors as $message) {
                    if (is_string($message)) {
                        return $message;
                    }
                }
            }
        }

        return 'Invalid client metadata.';
    }

    /**
     * Build a JSON response.
     *
     * @param array<string, mixed> $payload Response payload
     * @param int $status HTTP status code
     * @return \Cake\Http\Response
     */
    protected function json(array $payload, int $status): Response
    {
        return $this->response
            ->withStatus($status)
            ->withType('application/json')
            ->withStringBody(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
