<?php namespace Tests\Fixture;

use XF\Http\Reader;

/**
 * Stands in for XF\Http\Reader so ReaderClient can be tested without HTTP. Records how it was
 * called and returns whatever the test set up - including null, which is how the real reader
 * reports a request that never completed.
 */
class SpyReader extends Reader
{
    /** @var array{method: string, args: array<string, mixed>}|null */
    public ?array $call = null;

    public ?\Psr\Http\Message\ResponseInterface $response = null;

    public ?string $error = null;

    public function __construct()
    {
        // the real Reader takes two Guzzle clients; this one makes no requests
    }

    public function request($method, $url, array $limits = [], $saveTo = null, array $options = [], &$error = null)
    {
        return $this->record('request', $method, $url, $limits, $saveTo, $options, $error);
    }

    public function requestUntrusted($method, $url, array $limits = [], $saveTo = null, array $options = [], &$error = null)
    {
        return $this->record('requestUntrusted', $method, $url, $limits, $saveTo, $options, $error);
    }

    /**
     * @param array<mixed> $limits
     * @param array<mixed> $options
     * @param-out string|null $error
     */
    protected function record(string $readerMethod, mixed $method, mixed $url, array $limits, mixed $saveTo, array $options, mixed &$error = null): ?\Psr\Http\Message\ResponseInterface
    {
        $this->call = [
            'method' => $readerMethod,
            'args' => compact('method', 'url', 'limits', 'saveTo', 'options'),
        ];

        $error = $this->error;

        return $this->response;
    }
}
