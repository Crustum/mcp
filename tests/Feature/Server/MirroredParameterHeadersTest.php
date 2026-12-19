<?php
declare(strict_types=1);

use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Crustum\Mcp\Controller\ServerController;
use Crustum\Mcp\Server\Middleware\ValidateMcpHeaders;
use Crustum\Mcp\Server\Registrar;
use Crustum\Mcp\Test\Fixtures\MirroredHeaderServer;
use Crustum\Mcp\Test\Fixtures\MirroredHeaderTool;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Dispatch a JSON-RPC message to the mirrored-headers server through the MCP middleware + server stack.
 *
 * @param array<string, mixed> $message JSON-RPC message
 * @param array<string, string> $headers HTTP headers
 * @return \Cake\Http\Response
 */
function mirroredHeadersPost(array $message, array $headers = []): Response
{
    $environment = [
        'REQUEST_METHOD' => 'POST',
    ];

    foreach ($headers as $name => $value) {
        $environment['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
    }

    $serverRequest = (new ServerRequest([
        'url' => '/test-mcp-mirrored-headers',
        'environment' => $environment,
        'input' => json_encode($message, JSON_THROW_ON_ERROR),
        'params' => [
            'serverUri' => 'test-mcp-mirrored-headers',
        ],
    ]))->withParsedBody($message);

    $handler = new class ($serverRequest) implements RequestHandlerInterface
    {
        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            $controller = new ServerController($request);
            $controller->setResponse(new Response());

            $response = $controller->handle();

            return $response instanceof Response ? $response : new Response();
        }
    };

    $middleware = new ValidateMcpHeaders();

    $response = $middleware->process($serverRequest, $handler);

    return $response instanceof Response ? $response : new Response();
}

beforeEach(function (): void {
    Registrar::getInstance()->registerWeb('/test-mcp-mirrored-headers', MirroredHeaderServer::class);
});

afterEach(function (): void {
    Registrar::setInstance(null);
});

it('accepts mirrored parameter headers that match the body', function (array $arguments, array $headers): void {
    $message = mirroredHeaderToolMessage($arguments);

    $response = mirroredHeadersPost($message, [...mcpHeaders($message), ...$headers]);

    expect($response->getStatusCode())->toBe(200)
        ->and(json_decode((string)$response->getBody(), true)['result']['content'][0]['text'])->toBe("Region: {$arguments['region']}");
})->with([
    'plain value' => [['region' => 'us-west1'], ['Mcp-Param-Region' => 'us-west1']],
    'base64 value' => [['region' => 'Hello, 世界'], ['Mcp-Param-Region' => '=?base64?SGVsbG8sIOS4lueVjA==?=']],
    'value without the base64 suffix is literal' => [['region' => '=?base64?SGVsbG8='], ['Mcp-Param-Region' => '=?base64?SGVsbG8=']],
    'lowercase header name and whitespace' => [['region' => 'us-west1'], ['mcp-param-region' => "  us-west1\t"]],
    'integer value' => [['region' => 'us-west1', 'replicas' => 3], ['Mcp-Param-Region' => 'us-west1', 'Mcp-Param-Replicas' => '3']],
    'integer with a decimal point' => [['region' => 'us-west1', 'replicas' => 3], ['Mcp-Param-Region' => 'us-west1', 'Mcp-Param-Replicas' => '3.0']],
    'integer body sent as a whole float' => [['region' => 'us-west1', 'replicas' => 3.0], ['Mcp-Param-Region' => 'us-west1', 'Mcp-Param-Replicas' => '3']],
    'null body value without a header' => [['region' => 'us-west1', 'replicas' => null], ['Mcp-Param-Region' => 'us-west1']],
]);

it('rejects mirrored parameter headers that are missing, malformed, or contradict the body', function (array $arguments, array $headers, string $error): void {
    $message = mirroredHeaderToolMessage($arguments);

    $response = mirroredHeadersPost($message, [...mcpHeaders($message), ...$headers]);

    expect($response->getStatusCode())->toBe(400);

    expect(json_decode((string)$response->getBody(), true))->toEqual([
        'jsonrpc' => '2.0',
        'id' => 7,
        'error' => ['code' => -32020, 'message' => "Header mismatch: {$error}"],
    ]);
})->with([
    'missing header' => [['region' => 'us-west1'], [], 'The [Mcp-Param-Region] header is required.'],
    'invalid base64 padding' => [['region' => 'Hello'], ['Mcp-Param-Region' => '=?base64?SGVsbG8?='], 'The [Mcp-Param-Region] header value does not match the request body value at [/region].'],
    'invalid base64 characters' => [['region' => 'Hello'], ['Mcp-Param-Region' => '=?base64?SGVs!!!bG8=?='], 'The [Mcp-Param-Region] header value does not match the request body value at [/region].'],
    'base64 with whitespace' => [['region' => 'Hello'], ['Mcp-Param-Region' => '=?base64?S G V s bG8=?='], 'The [Mcp-Param-Region] header value does not match the request body value at [/region].'],
    'raw non-ascii value' => [['region' => 'Hello, 世界'], ['Mcp-Param-Region' => 'Hello, 世界'], 'The [Mcp-Param-Region] header value contains invalid characters.'],
    'different value' => [['region' => 'us-west1'], ['Mcp-Param-Region' => 'eu-west1'], 'The [Mcp-Param-Region] header value does not match the request body value at [/region].'],
    'different integer' => [['region' => 'us-west1', 'replicas' => 3], ['Mcp-Param-Region' => 'us-west1', 'Mcp-Param-Replicas' => '3.5'], 'The [Mcp-Param-Replicas] header value does not match the request body value at [/replicas].'],
    'non-numeric integer header' => [['region' => 'us-west1', 'replicas' => 3], ['Mcp-Param-Region' => 'us-west1', 'Mcp-Param-Replicas' => 'three'], 'The [Mcp-Param-Replicas] header value does not match the request body value at [/replicas].'],
    'header without a body value' => [['region' => 'us-west1'], ['Mcp-Param-Region' => 'us-west1', 'Mcp-Param-Replicas' => '3'], 'The [Mcp-Param-Replicas] header is present but the request body has no [/replicas] argument.'],
    'body value of the wrong type' => [['region' => 'us-west1', 'replicas' => 'three'], ['Mcp-Param-Region' => 'us-west1', 'Mcp-Param-Replicas' => 'three'], 'The [/replicas] argument is not a valid [integer].'],
]);

it('does not expect mirrored parameter headers outside of HTTP', function (): void {
    MirroredHeaderServer::tool(MirroredHeaderTool::class, ['region' => 'us-west1'])
        ->assertOk()
        ->assertSee('Region: us-west1');
});
