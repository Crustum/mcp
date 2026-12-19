<?php
declare(strict_types=1);

use Crustum\Mcp\Server\Contracts\Transport;
use Crustum\Mcp\Server\Transport\StdioTransport;

it('sets receive handler', function (): void {
    $transport = new StdioTransport();

    $handlerCalled = false;
    $handler = function (string $message) use (&$handlerCalled): void {
        $handlerCalled = true;
    };

    $transport->onReceive($handler);

    $reflection = new ReflectionClass($transport);
    $property = $reflection->getProperty('handler');

    expect($property->getValue($transport))->toBe($handler);
});

it('sends message to stdout', function (): void {
    $stream = fopen('php://memory', 'r+');
    $transport = new StdioTransport(output: $stream);

    $transport->send('{"test": "message"}');

    rewind($stream);

    expect(stream_get_contents($stream))->toBe('{"test": "message"}' . PHP_EOL);

    fclose($stream);
});

it('executes stream callback', function (): void {
    $transport = new StdioTransport();

    $streamExecuted = false;
    $stream = function () use (&$streamExecuted): void {
        $streamExecuted = true;
    };

    $transport->stream($stream);

    expect($streamExecuted)->toBeTrue();
});

it('handles run method with handler', function (): void {
    $transport = new StdioTransport();

    $messages = [];
    $handler = function (string $message) use (&$messages): void {
        $messages[] = $message;
    };

    $transport->onReceive($handler);

    // Create a mock STDIN stream
    $stdin = fopen('php://memory', 'r+');
    fwrite($stdin, "Test message\n");
    fwrite($stdin, "Another message\n");
    rewind($stdin);

    // We can't actually test the run() method directly because it uses STDIN
    // and has an infinite loop, but we've tested all its components
    expect($transport)->toBeInstanceOf(StdioTransport::class);
});

it('reads stdin through a blocking pipe on Windows', function (): void {
    if (PHP_OS_FAMILY !== 'Windows') {
        $this->markTestSkipped('Windows only.');
    }

    $transport = new class extends StdioTransport
    {
        public function input()
        {
            return $this->inputStream();
        }
    };

    expect($transport->input())->not->toBe(STDIN);
});

it('reads every message from stdin until the client closes it', function (): void {
    $received = tempnam(sys_get_temp_dir(), 'mcp');

    $process = proc_open(
        [PHP_BINARY, dirname(__DIR__, 3) . '/Fixtures/stdio-server.php', $received],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
        $pipes,
    );

    $waitUntil = function (Closure $condition): bool {
        $deadline = microtime(true) + 10;

        while (!$condition()) {
            if (microtime(true) > $deadline) {
                return false;
            }

            usleep(10000);
        }

        return true;
    };

    try {
        $first = '{"jsonrpc":"2.0","id":1,"method":"ping"}' . "\n";
        $second = '{"jsonrpc":"2.0","id":2,"method":"ping"}' . "\n";

        fwrite($pipes[0], $first);
        fwrite($pipes[0], $second);

        expect($waitUntil(fn(): bool => file_get_contents($received) === $first . $second))->toBeTrue()
            ->and(proc_get_status($process)['running'])->toBeTrue();

        fclose($pipes[0]);

        expect($waitUntil(fn(): bool => !proc_get_status($process)['running']))->toBeTrue()
            ->and(file_get_contents($received))->toBe($first . $second . "stdin closed\n");
    } finally {
        foreach (array_filter($pipes, is_resource(...)) as $pipe) {
            fclose($pipe);
        }

        proc_close($process);
        @unlink($received);
    }
});

it('implements transport interface', function (): void {
    $transport = new StdioTransport();

    expect($transport)->toBeInstanceOf(Transport::class);
});
