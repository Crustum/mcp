<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Cake\Http\ServerRequest;
use Cake\ORM\TableRegistry;
use Crustum\Mcp\Controller\OAuthRegisterController;
use Crustum\Mcp\Server\Registrar;
use Crustum\Tessera\ClientRepository;
use Crustum\Tessera\Model\Entity\Client;
use Crustum\Tessera\Tessera;

function oauthRegisterController(): OAuthRegisterController
{
    return new OAuthRegisterController(new ServerRequest([
        'environment' => ['REQUEST_METHOD' => 'POST'],
    ]));
}

function oauthRegisterRequest(array $data): OAuthRegisterController
{
    return new OAuthRegisterController(new ServerRequest([
        'environment' => ['REQUEST_METHOD' => 'POST'],
        'post' => $data,
    ]));
}

function invokeOAuthRegisterMethod(OAuthRegisterController $controller, string $method, array $arguments = []): mixed
{
    $reflection = new ReflectionClass($controller);
    $reflectionMethod = $reflection->getMethod($method);

    return $reflectionMethod->invoke($controller, ...$arguments);
}

function createOauthClientsTable(string $table = 'oauth_clients', bool $withMetadata = true, bool $withGrantTypes = true): void
{
    $metadataColumns = $withMetadata ? ['logo_uri', 'client_uri'] : [];

    oauthTestCreateTable(oauthTestClientsSchema($metadataColumns, true, $withGrantTypes, null, $table));
}

/**
 * Custom client entity with metadata support (mutator equivalent).
 */
class CustomMetadataClient extends Client
{
    /**
     * @var array<string, bool>
     */
    protected array $_accessible = [
        'logo_uri' => true,
        'client_uri' => true,
    ];

    /**
     * Normalize the logo URI on set.
     *
     * @param mixed $value Logo URI
     * @return mixed
     */
    protected function _setLogoUri(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }

        return strtolower($value);
    }
}

/**
 * Custom client entity with default scopes (adapted fixture).
 */
class DefaultScopesClient extends Client
{
    /**
     * @param array<string, mixed> $properties Entity properties
     * @param array<string, mixed> $options Entity options
     */
    public function __construct(array $properties = [], array $options = [])
    {
        parent::__construct($properties, $options);

        if ($this->get('scopes') === null) {
            $this->set('scopes', []);
        }
    }
}

beforeEach(function (): void {
    Configure::write('Mcp.redirect_domains', ['*']);
    Configure::write('Mcp.custom_schemes', []);
    Configure::write('Mcp.stateless_clients', true);
    Tessera::$clientUuids = true;
    Tessera::useClientModel(Client::class);
});

afterEach(function (): void {
    TableRegistry::getTableLocator()->clear();
});

it('resolves the client name from client_name', function (): void {
    $controller = oauthRegisterController();

    expect(invokeOAuthRegisterMethod($controller, 'resolveClientName', [[
        'client_name' => 'Cursor',
        'redirect_uris' => ['https://example.com/callback'],
    ]]))->toBe('Cursor');
});

it('falls back to the redirect host when no client name is provided', function (): void {
    $controller = oauthRegisterController();

    expect(invokeOAuthRegisterMethod($controller, 'resolveClientName', [[
        'redirect_uris' => ['https://example.com/callback'],
    ]]))->toBe('example.com');
});

it('accepts localhost redirects when localhost is allowed', function (): void {
    Configure::write('Mcp.redirect_domains', ['http://localhost']);

    $controller = oauthRegisterController();

    expect(invokeOAuthRegisterMethod($controller, 'validateRedirectUri', [
        'http://localhost:3000/callback',
    ]))->toBeTrue();
});

it('rejects redirects outside the allow-list', function (): void {
    Configure::write('Mcp.redirect_domains', ['https://allowed.example/']);

    $controller = oauthRegisterController();

    expect(invokeOAuthRegisterMethod($controller, 'validateRedirectUri', [
        'https://evil.example/callback',
    ]))->toBe('redirect_uris is not a permitted redirect domain.');
});

it('rejects missing redirect uris during validation', function (): void {
    $controller = oauthRegisterController();
    $validator = invokeOAuthRegisterMethod($controller, 'createValidator');

    $errors = $validator->validate([]);

    expect($errors)->toHaveKey('redirect_uris');
});

it('documents the advertised oauth scope constant', function (): void {
    expect(Registrar::OAUTH_SCOPE)->toBe('mcp:use');
});

it('rejects invalid client metadata urls', function (): void {
    $controller = oauthRegisterController();
    $validator = invokeOAuthRegisterMethod($controller, 'createValidator');

    $tooLong = 'https://app.example/' . str_repeat('a', 2048);

    foreach (['logo_uri', 'client_uri'] as $field) {
        foreach (['not-a-url', 'ftp://app.example/logo.png', 42, $tooLong] as $value) {
            $errors = $validator->validate([
                'redirect_uris' => ['https://app.example/callback'],
                $field => $value,
            ]);

            expect($errors)->toHaveKey($field);
        }
    }
});

it('accepts valid logo and client uris', function (): void {
    $controller = oauthRegisterController();
    $validator = invokeOAuthRegisterMethod($controller, 'createValidator');

    $errors = $validator->validate([
        'redirect_uris' => ['https://app.example/callback'],
        'logo_uri' => 'https://app.example/logo.png',
        'client_uri' => 'http://app.example/',
    ]);

    expect($errors)->toBe([]);
});

it('allows missing logo and client uris', function (): void {
    $controller = oauthRegisterController();
    $validator = invokeOAuthRegisterMethod($controller, 'createValidator');

    $errors = $validator->validate([
        'redirect_uris' => ['https://app.example/callback'],
    ]);

    expect($errors)->toBe([]);
});

it('reports non-string redirect items with per-item messages', function (): void {
    $controller = oauthRegisterController();

    $itemErrors = invokeOAuthRegisterMethod($controller, 'redirectUriItemErrors', [[
        'redirect_uris' => [42],
    ]]);

    expect($itemErrors)->toBe(['redirect_uris.0' => 'redirect_uris.0 is not a valid URL.']);
});

it('prefers redirect errors over metadata errors', function (): void {
    $controller = oauthRegisterController();
    $validator = invokeOAuthRegisterMethod($controller, 'createValidator');

    $data = [
        'redirect_uris' => ['not-a-url'],
        'logo_uri' => 'ftp://app.example/logo.png',
    ];
    $errors = $validator->validate($data);

    expect($errors)->not->toBe([])
        ->and(invokeOAuthRegisterMethod($controller, 'firstRedirectUriError', [$data, $errors]))
        ->toBe('redirect_uris.0 is not a valid URL.');
});

it('describes the redirect error when an earlier rule also fails', function (): void {
    $controller = oauthRegisterController();
    $validator = invokeOAuthRegisterMethod($controller, 'createValidator');

    $data = ['logo_uri' => 'not-a-url'];
    $errors = $validator->validate($data);

    $message = invokeOAuthRegisterMethod($controller, 'firstRedirectUriError', [$data, $errors]);

    expect($message)->not->toBe('')
        ->and($message)->toBe(invokeOAuthRegisterMethod($controller, 'firstRedirectUriMessage', [$errors]));
});

it('returns invalid_redirect_uri for non-string redirect items', function (): void {
    $controller = oauthRegisterRequest(['redirect_uris' => [42]]);

    $response = $controller->register();

    expect($response->getStatusCode())->toBe(400)
        ->and(json_decode((string)$response->getBody(), true))->toBe([
            'error' => 'invalid_redirect_uri',
            'error_description' => 'redirect_uris.0 is not a valid URL.',
        ]);
});

it('returns invalid_client_metadata for bad logo uris', function (): void {
    $controller = oauthRegisterRequest([
        'redirect_uris' => ['https://app.example/callback'],
        'logo_uri' => 'ftp://app.example/logo.png',
    ]);

    $response = $controller->register();

    expect($response->getStatusCode())->toBe(400)
        ->and(json_decode((string)$response->getBody(), true))->toBe([
            'error' => 'invalid_client_metadata',
            'error_description' => 'The provided value must be an http(s) URL.',
        ]);
});

it('ignores metadata for non-entity clients', function (): void {
    $controller = oauthRegisterController();

    $metadata = invokeOAuthRegisterMethod($controller, 'persistClientMetadata', [
        new stdClass(),
        ['logo_uri' => 'https://app.example/logo.png'],
    ]);

    expect($metadata)->toBe([]);
});

it('returns empty metadata when the table lacks the columns', function (): void {
    oauthTestDropTable('oauth_clients');
    TableRegistry::getTableLocator()->clear();
    createOauthClientsTable('oauth_clients', false);

    $controller = oauthRegisterController();

    $metadata = invokeOAuthRegisterMethod($controller, 'persistClientMetadata', [
        new Client(['name' => 'Plain']),
        ['logo_uri' => 'https://app.example/logo.png'],
    ]);

    expect($metadata)->toBe([]);

    oauthTestDropTable('oauth_clients');
    TableRegistry::getTableLocator()->clear();
});

it('includes metadata in the 201 response when the table supports the columns', function (): void {
    createOauthClientsTable();
    TableRegistry::getTableLocator()->remove('Tessera.Clients');

    $controller = oauthRegisterRequest([
        'redirect_uris' => ['https://example.com/callback'],
        'logo_uri' => 'https://example.com/logo.png',
        'client_uri' => 'https://example.com/',
    ]);

    $response = $controller->register();

    expect($response->getStatusCode())->toBe(201);

    $body = json_decode((string)$response->getBody(), true);

    expect($body['logo_uri'])->toBe('https://example.com/logo.png')
        ->and($body['client_uri'])->toBe('https://example.com/');
});

it('persists metadata for supporting custom entities', function (): void {
    createOauthClientsTable();
    TableRegistry::getTableLocator()->remove('Tessera.Clients');

    $client = (new ClientRepository())->createAuthorizationCodeGrantClient(
        'Custom',
        ['https://app.example/callback'],
        false,
    );

    Tessera::clientsTable()->setEntityClass('\\' . CustomMetadataClient::class);

    $controller = oauthRegisterController();

    $metadata = invokeOAuthRegisterMethod($controller, 'persistClientMetadata', [$client, [
        'logo_uri' => 'https://APP.EXAMPLE/Logo.PNG',
        'client_uri' => 'https://app.example/',
    ]]);

    expect($metadata)->toMatchArray([
        'logo_uri' => 'https://app.example/logo.png',
        'client_uri' => 'https://app.example/',
    ]);
});

it('detects customized client creation in repositories', function (): void {
    $controller = oauthRegisterController();

    expect(invokeOAuthRegisterMethod($controller, 'customizesClientCreation', [new ClientRepository()]))->toBeFalse();

    $customGrant = new class extends ClientRepository
    {
        /**
         * @inheritDoc
         */
        public function createAuthorizationCodeGrantClient(string $name, array $redirectUris, bool $confidential = true, ?\Crustum\Tessera\Contracts\OAuthenticatable $user = null, bool $enableDeviceFlow = false): Client
        {
            return parent::createAuthorizationCodeGrantClient($name, $redirectUris, $confidential, $user, $enableDeviceFlow);
        }
    };

    expect(invokeOAuthRegisterMethod($controller, 'customizesClientCreation', [$customGrant]))->toBeTrue();

    $customCreate = new class extends ClientRepository
    {
        /**
         * @inheritDoc
         */
        protected function create(string $name, array $grantTypes, array $redirectUris = [], ?string $provider = null, bool $confidential = true, ?\Crustum\Tessera\Contracts\OAuthenticatable $user = null): Client
        {
            return parent::create($name, $grantTypes, $redirectUris, $provider, $confidential, $user);
        }
    };

    expect(invokeOAuthRegisterMethod($controller, 'customizesClientCreation', [$customCreate]))->toBeTrue();
});

it('detects database scope defaults across drivers', function (string $default, bool $expected): void {
    $controller = oauthRegisterController();

    expect(invokeOAuthRegisterMethod($controller, 'hasDefaultClientScopes', [new Client(), $default]))->toBe($expected);
})->with([
    'empty' => ['', false],
    'null' => ['NULL', false],
    'sql server null' => ['(NULL)', false],
    'postgres null' => ['NULL::json', false],
    'quoted' => ["'[]'", true],
    'sql server' => ["('[]')", true],
    'postgres' => ["'[]'::json", true],
    'mysql expression' => ['(json_array())', true],
    'mysql charset literal' => ["_utf8mb4'[]'", true],
]);

it('falls back when the client model carries default scopes', function (): void {
    createOauthClientsTable();
    TableRegistry::getTableLocator()->remove('Tessera.Clients');
    Tessera::useClientModel('\\' . DefaultScopesClient::class);

    $controller = oauthRegisterController();

    expect(invokeOAuthRegisterMethod($controller, 'statelessClientModel', [new ClientRepository()]))->toBeNull()
        ->and(invokeOAuthRegisterMethod($controller, 'hasDefaultClientScopes', [new DefaultScopesClient(), null]))->toBeTrue();
});

it('returns null stateless model when disabled, uuid-less, or the grants column is missing', function (): void {
    $controller = oauthRegisterController();

    createOauthClientsTable();
    TableRegistry::getTableLocator()->remove('Tessera.Clients');

    Configure::write('Mcp.stateless_clients', false);
    expect(invokeOAuthRegisterMethod($controller, 'statelessClientModel', [new ClientRepository()]))->toBeNull();

    Configure::write('Mcp.stateless_clients', true);
    Tessera::$clientUuids = false;
    expect(invokeOAuthRegisterMethod($controller, 'statelessClientModel', [new ClientRepository()]))->toBeNull();
    Tessera::$clientUuids = true;

    expect(invokeOAuthRegisterMethod($controller, 'statelessClientModel', [new stdClass()]))->toBeNull();

    createOauthClientsTable('oauth_clients', true, false);
    TableRegistry::getTableLocator()->remove('Tessera.Clients');
    expect(invokeOAuthRegisterMethod($controller, 'statelessClientModel', [new ClientRepository()]))->toBeNull();
});

it('detects custom creation listeners on the clients table', function (): void {
    createOauthClientsTable();
    TableRegistry::getTableLocator()->remove('Tessera.Clients');

    $controller = oauthRegisterController();

    expect(invokeOAuthRegisterMethod($controller, 'hasClientCreationListeners'))->toBeFalse();

    Tessera::clientsTable()->getEventManager()->on('Model.afterSave', static fn(): null => null);

    expect(invokeOAuthRegisterMethod($controller, 'hasClientCreationListeners'))->toBeTrue();
});

it('resolves supported metadata columns from the clients table schema', function (): void {
    $controller = oauthRegisterController();

    createOauthClientsTable();
    TableRegistry::getTableLocator()->remove('Tessera.Clients');
    expect(invokeOAuthRegisterMethod($controller, 'supportedMetadataColumns', [new Client()]))->toBe(['logo_uri', 'client_uri']);

    createOauthClientsTable('oauth_clients', false);
    TableRegistry::getTableLocator()->remove('Tessera.Clients');
    expect(invokeOAuthRegisterMethod($controller, 'supportedMetadataColumns', [new Client()]))->toBe([]);
});

it('returns stateless client metadata transformed by a custom client model', function (): void {
    createOauthClientsTable();
    TableRegistry::getTableLocator()->remove('Tessera.Clients');
    Tessera::useClientModel('\\' . CustomMetadataClient::class);

    try {
        $controller = oauthRegisterRequest([
            'redirect_uris' => ['https://example.com/callback'],
            'logo_uri' => 'https://example.com/LOGO.png',
        ]);

        $response = $controller->register();
    } finally {
        Tessera::useClientModel(Client::class);
        TableRegistry::getTableLocator()->clear();
    }

    expect($response->getStatusCode())->toBe(201);

    $body = json_decode((string)$response->getBody(), true);

    expect($body['logo_uri'])->toBe('https://example.com/logo.png')
        ->and(str_starts_with((string)$body['client_id'], ClientRepository::STATELESS_PREFIX))->toBeTrue();
});

it('stores clients when the repository customizes client creation', function (): void {
    createOauthClientsTable();
    TableRegistry::getTableLocator()->remove('Tessera.Clients');

    $repository = new class extends ClientRepository
    {
        public bool $statelessCalled = false;

        /**
         * @param array<string, mixed> $attributes Extra attributes
         */
        public function createStatelessAuthorizationCodeGrantClient(string $name, array $redirectUris, array $attributes = []): string
        {
            $this->statelessCalled = true;

            return ClientRepository::STATELESS_PREFIX . 'unused';
        }

        /**
         * @inheritDoc
         */
        public function createAuthorizationCodeGrantClient(string $name, array $redirectUris, bool $confidential = true, ?\Crustum\Tessera\Contracts\OAuthenticatable $user = null, bool $enableDeviceFlow = false): Client
        {
            return parent::createAuthorizationCodeGrantClient($name, $redirectUris, $confidential, $user, $enableDeviceFlow);
        }
    };
    instance(ClientRepository::class, $repository);

    $response = oauthRegisterRequest([
        'redirect_uris' => ['http://localhost:3000/callback'],
    ])->register();

    expect($response->getStatusCode())->toBe(201)
        ->and($repository->statelessCalled)->toBeFalse();

    $body = json_decode((string)$response->getBody(), true);

    expect(str_starts_with((string)$body['client_id'], ClientRepository::STATELESS_PREFIX))->toBeFalse()
        ->and(Tessera::clientsTable()->find()->count())->toBe(1);
});

it('returns a server error when the stateless client cannot be created', function (): void {
    createOauthClientsTable();
    TableRegistry::getTableLocator()->remove('Tessera.Clients');

    $repository = new class extends ClientRepository
    {
        /**
         * @param array<string, mixed> $attributes Extra attributes
         */
        public function createStatelessAuthorizationCodeGrantClient(string $name, array $redirectUris, array $attributes = []): string
        {
            throw new RuntimeException('Encryption failed.');
        }
    };
    instance(ClientRepository::class, $repository);

    $response = oauthRegisterRequest([
        'redirect_uris' => ['http://localhost:3000/callback'],
    ])->register();

    expect($response->getStatusCode())->toBe(500)
        ->and(json_decode((string)$response->getBody(), true))->toBe([
            'error' => 'server_error',
            'error_description' => 'The client could not be registered.',
        ])
        ->and(Tessera::clientsTable()->find()->count())->toBe(0);
});

it('accepts redirect uris matching wildcard redirect domains', function (string $domain, string $redirect): void {
    Configure::write('Mcp.redirect_domains', [$domain]);

    $controller = oauthRegisterController();

    expect(invokeOAuthRegisterMethod($controller, 'validateRedirectUri', [$redirect]))->toBeTrue();
})->with([
    'wildcard path' => [
        'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-*',
        'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-123-app_example_com',
    ],
    'wildcard host' => [
        'https://*.example.com/*',
        'https://tenant.example.com/oauth/callback',
    ],
    'wildcard host and path' => [
        'https://*.example.com/callback-*',
        'https://tenant.example.com/callback-123',
    ],
    'wildcard host without a path' => [
        'https://*.example.com',
        'https://tenant.example.com/oauth/callback',
    ],
    'wildcard path with a query' => [
        'https://*.example.com/*',
        'https://tenant.example.com/oauth/callback?state=1',
    ],
    'wildcard host in a different case' => [
        'https://*.example.com/*',
        'https://Tenant.Example.com/oauth/callback',
    ],
]);

it('rejects redirect uris outside wildcard redirect domains', function (string $domain, string $redirect): void {
    Configure::write('Mcp.redirect_domains', [$domain]);

    $controller = oauthRegisterController();

    expect(invokeOAuthRegisterMethod($controller, 'validateRedirectUri', [$redirect]))
        ->toBe('redirect_uris is not a permitted redirect domain.');
})->with([
    'different path' => [
        'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-*',
        'https://oauth-redirect.googleusercontent.com/r/another-project',
    ],
    'configured host suffix appears only in the path' => [
        'https://*.example.com/*',
        'https://outside.example/callback.example.com/oauth',
    ],
    'configured path suffix appears only in the query' => [
        'https://example.com/callback-*/finish',
        'https://example.com/callback-123?next=/finish',
    ],
    'dot segments escape the wildcard path' => [
        'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-*',
        'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-1/../../r/other',
    ],
    'encoded dot segments escape the wildcard path' => [
        'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-*',
        'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-1/%2e%2e%2F%2e%2e%2Fr/other',
    ],
]);

it('removes the stored client when a confidential client comes back without a plain secret', function (): void {
    createOauthClientsTable();
    TableRegistry::getTableLocator()->remove('Tessera.Clients');

    $repository = new class extends ClientRepository
    {
        /**
         * @inheritDoc
         */
        public function createAuthorizationCodeGrantClient(string $name, array $redirectUris, bool $confidential = true, ?\Crustum\Tessera\Contracts\OAuthenticatable $user = null, bool $enableDeviceFlow = false): Client
        {
            return parent::createAuthorizationCodeGrantClient($name, $redirectUris, false, $user, $enableDeviceFlow);
        }
    };
    instance(ClientRepository::class, $repository);

    $response = oauthRegisterRequest([
        'redirect_uris' => ['http://localhost:3000/callback'],
        'token_endpoint_auth_method' => 'client_secret_basic',
    ])->register();

    expect($response->getStatusCode())->toBe(500)
        ->and(json_decode((string)$response->getBody(), true))->toBe([
            'error' => 'server_error',
            'error_description' => 'The client could not be registered.',
        ])
        ->and(Tessera::clientsTable()->find()->count())->toBe(0);
});
