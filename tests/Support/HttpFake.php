<?php
declare(strict_types=1);

namespace Crustum\Mcp\Test\Support;

use Cake\Http\Client;
use Cake\Http\Client\Exception\NetworkException;
use Cake\Http\Client\Response;
use PHPUnit\Framework\AssertionFailedError;
use Psr\Http\Message\RequestInterface;

/**
 * HTTP fake built on Cake HttpClient mock responses.
 */
class HttpFake
{
    /**
     * Hosts covered by the `*` wildcard pattern.
     *
     * Cake 6 mock matching only supports exact URLs and trailing `/*`
     * suffix patterns, so a bare `*` (catch-all in Cake 5) is expanded
     * to per-host patterns. Add new hosts here when tests use `*` fakes
     * against them.
     *
     * @var array<int, string>
     */
    protected const WILDCARD_HOSTS = ['mcp.test', 'auth.test', 'metadata.test', 'example.test', 'custom.test'];

    /**
     * Recorded outbound HTTP requests with their options.
     *
     * @var array<int, \Crustum\Mcp\Test\Support\HttpFakeRequest>
     */
    public static array $recorded = [];

    /**
     * Clear mocked responses and recorded requests.
     *
     * @return void
     */
    public static function clear(): void
    {
        Client::clearMockResponses();
        static::$recorded = [];
    }

    /**
     * Build a mock HTTP response.
     *
     * @param mixed $body Response body
     * @param int $status HTTP status code
     * @param array<string, string> $headers Response headers
     * @return \Cake\Http\Client\Response
     */
    public static function response(mixed $body = '', int $status = 200, array $headers = []): Response
    {
        if (is_array($body)) {
            $body = json_encode($body);
            $headers = array_merge(['Content-Type' => 'application/json'], $headers);
        }

        $headerLines = array_merge(["HTTP/1.1 {$status}"], static::formatHeaders($headers));

        return new Response($headerLines, (string)$body);
    }

    /**
     * Register mocked HTTP responses.
     *
     * @param array<string, \Cake\Http\Client\Response> $map URL map
     * @return void
     */
    public static function fake(array $map = []): void
    {
        static::clear();

        foreach ($map as $url => $response) {
            static::register($url, $response);
        }
    }

    /**
     * Begin a sequential mock response queue.
     *
     * @return \Crustum\Mcp\Test\Support\HttpFakeSequence
     */
    public static function fakeSequence(): HttpFakeSequence
    {
        static::clear();

        return new HttpFakeSequence();
    }

    /**
     * Register a handler that throws for DELETE requests and a response for others.
     *
     * @param \Cake\Http\Client\Response $response Response for non-DELETE requests
     * @param string $message Network failure message
     * @return void
     */
    public static function failDeleteRequests(Response $response, string $message = 'connection lost'): void
    {
        static::clear();

        foreach (static::wildcardPatterns() as $pattern) {
            Client::addMockResponse('DELETE', $pattern, static::response(), [
                'match' => static function (RequestInterface $request, array $options = []) use ($message): bool {
                    static::record($request, $options);

                    throw new NetworkException($message, $request);
                },
            ]);
        }

        static::register('*', $response);
    }

    /**
     * Register a handler that always throws a network exception.
     *
     * @param string $message Network failure message
     * @return void
     */
    public static function throwNetworkException(string $message = 'timed out'): void
    {
        static::clear();

        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            foreach (static::wildcardPatterns() as $pattern) {
                Client::addMockResponse($method, $pattern, static::response(), [
                    'match' => static function (RequestInterface $request, array $options = []) use ($message): bool {
                        static::record($request, $options);

                        throw new NetworkException($message, $request);
                    },
                ]);
            }
        }
    }

    /**
     * Assert that at least one request satisfied the callback.
     *
     * @param callable(\Crustum\Mcp\Test\Support\HttpFakeRequest|array<string, mixed>): bool $callback Request matcher
     * @return void
     */
    public static function assertSent(callable $callback): void
    {
        foreach (static::$recorded as $request) {
            if ($callback($request)) {
                return;
            }
        }

        throw new AssertionFailedError('An expected HTTP request was not recorded.');
    }

    /**
     * Assert that no request satisfied the callback.
     *
     * @param callable(\Crustum\Mcp\Test\Support\HttpFakeRequest): bool $callback Request matcher
     * @return void
     */
    public static function assertNotSent(callable $callback): void
    {
        foreach (static::$recorded as $request) {
            if ($callback($request)) {
                throw new AssertionFailedError('An unexpected HTTP request was recorded.');
            }
        }
    }

    /**
     * Assert that no HTTP requests were recorded.
     *
     * @return void
     */
    public static function assertNothingSent(): void
    {
        if (static::$recorded !== []) {
            throw new AssertionFailedError('Unexpected HTTP requests were recorded.');
        }
    }

    /**
     * Assert the exact number of recorded HTTP requests.
     *
     * @param int $count Expected request count
     * @return void
     */
    public static function assertSentCount(int $count): void
    {
        $actual = count(static::$recorded);

        if ($actual !== $count) {
            throw new AssertionFailedError(
                sprintf('Expected %d HTTP requests to be recorded but found %d.', $count, $actual),
            );
        }
    }

    /**
     * Assert requests matched the callbacks in the recorded order.
     *
     * @param array<int, callable(\Crustum\Mcp\Test\Support\HttpFakeRequest): bool> $callbacks Ordered request matchers
     * @return void
     */
    public static function assertSentInOrder(array $callbacks): void
    {
        $remaining = $callbacks;
        $index = 0;

        foreach (static::$recorded as $request) {
            if ($remaining === []) {
                break;
            }

            if ($remaining[0]($request)) {
                array_shift($remaining);
            }

            $index++;
        }

        if ($remaining !== []) {
            throw new AssertionFailedError(
                sprintf(
                    'Expected %d HTTP requests in order but only matched %d.',
                    count($callbacks),
                    count($callbacks) - count($remaining),
                ),
            );
        }
    }

    /**
     * Register a mock response for all HTTP methods.
     *
     * @param string $url URL, trailing `/*` suffix pattern, or `*` catch-all for the registered test hosts
     * @param \Cake\Http\Client\Response $response Mock response
     * @return void
     */
    public static function register(string $url, Response $response): void
    {
        $patterns = $url === '*' ? static::wildcardPatterns() : [$url];

        foreach ($patterns as $pattern) {
            foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
                Client::addMockResponse($method, $pattern, $response, [
                    'match' => static function (RequestInterface $request, array $options = []) use ($method): bool {
                        if ($request->getMethod() !== $method) {
                            return false;
                        }

                        static::record($request, $options);

                        return true;
                    },
                ]);
            }
        }
    }

    /**
     * Expand the `*` catch-all into per-host suffix patterns Cake 6 can match.
     *
     * @return array<int, string>
     */
    protected static function wildcardPatterns(): array
    {
        $patterns = [];

        foreach (static::WILDCARD_HOSTS as $host) {
            $patterns[] = 'https://' . $host . '/*';
            $patterns[] = 'http://' . $host . '/*';
        }

        return $patterns;
    }

    /**
     * Record an outbound HTTP request.
     *
     * @param \Psr\Http\Message\RequestInterface $request HTTP request
     * @param array<string, mixed> $options Request options
     * @return void
     */
    public static function record(RequestInterface $request, array $options = []): void
    {
        static::$recorded[] = HttpFakeRequest::from($request, $options);
    }

    /**
     * Format header map into HTTP header lines.
     *
     * @param array<string, string> $headers Header map
     * @return array<int, string>
     */
    protected static function formatHeaders(array $headers): array
    {
        $lines = [];

        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        return $lines;
    }
}

/**
 * Sequential HTTP fake response builder.
 */
final class HttpFakeSequence
{
    /**
     * Queued mock responses.
     *
     * @var array<int, \Cake\Http\Client\Response>
     */
    protected array $responses = [];

    /**
     * Fallback response when the queue is exhausted.
     *
     * @var \Cake\Http\Client\Response|null
     */
    protected ?Response $emptyResponse = null;

    /**
     * Push a response onto the sequence.
     *
     * @param mixed $body Response body
     * @param int $status HTTP status code
     * @param array<string, string> $headers Response headers
     * @return self
     */
    public function push(mixed $body = '', int $status = 200, array $headers = []): self
    {
        $this->responses[] = HttpFake::response($body, $status, $headers);

        return $this;
    }

    /**
     * Set the fallback response when the sequence is exhausted.
     *
     * @param \Cake\Http\Client\Response $response Fallback response
     * @return self
     */
    public function whenEmpty(Response $response): self
    {
        $this->emptyResponse = $response;

        return $this;
    }

    /**
     * Register the sequence with the HTTP client mock adapter.
     *
     * @return void
     */
    public function register(): void
    {
        foreach ($this->responses as $response) {
            HttpFake::register('*', $response);
        }

        if ($this->emptyResponse instanceof Response) {
            HttpFake::register('*', $this->emptyResponse);
        }

        $this->registered = true;
    }

    /**
     * Register pending responses when the builder is discarded.
     */
    public function __destruct()
    {
        if (!$this->registered && $this->responses !== []) {
            $this->register();
        }
    }

    /**
     * Whether the sequence has been registered.
     *
     * @var bool
     */
    protected bool $registered = false;
}
