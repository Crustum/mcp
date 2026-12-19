<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Transport;

use Closure;
use Crustum\Mcp\Server\Contracts\Transport;
use Psr\Http\Message\ServerRequestInterface;

/**
 * STDIO transport for local MCP server processes.
 */
class StdioTransport implements Transport
{
    /**
     * @param (\Closure(string): void)|null $handler Message handler
     * @param resource|null $output Output stream, STDOUT when null
     */
    public function __construct(
        protected ?Closure $handler = null,
        protected $output = null,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function onReceive(Closure $handler): void
    {
        $this->handler = $handler;
    }

    /**
     * @inheritDoc
     */
    public function send(string $message): void
    {
        fwrite($this->output ?? STDOUT, $message . PHP_EOL);
    }

    /**
     * @inheritDoc
     */
    public function run(): null
    {
        $input = $this->inputStream();

        while (!feof($input)) {
            $line = fgets($input);

            if ($line === false) {
                usleep(10000);

                continue;
            }

            if (is_callable($this->handler)) {
                ($this->handler)($line);
            }
        }

        return null;
    }

    /**
     * @inheritDoc
     */
    public function stream(Closure $stream): void
    {
        $stream();
    }

    /**
     * Get the stream to read messages from, using a blocking pipe on Windows so idle reads never report a false end of input.
     *
     * @return resource
     */
    protected function inputStream()
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $stream = fopen('php://stdin', 'rb', false, stream_context_create([
                'pipe' => ['blocking' => true],
            ]));

            if ($stream !== false) {
                return $stream;
            }
        }

        stream_set_blocking(STDIN, false);

        return STDIN;
    }

    /**
     * @inheritDoc
     */
    public function httpRequest(): ?ServerRequestInterface
    {
        return null;
    }
}
