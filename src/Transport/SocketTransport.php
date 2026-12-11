<?php

declare(strict_types=1);

namespace IQStream\Transport;

use Composer\InstalledVersions;
use IQStream\Answer;
use IQStream\Exceptions\InvalidArgumentException;
use IQStream\ServerUrl;
use IQStream\StreamId;
use SensitiveParameter;

use function class_exists;
use function implode;
use function min;
use function preg_match;
use function strlen;

/**
 * HTTP/1.1 over PHP's own sockets, with nothing to install: the server takes publish requests over HTTP/1.1
 * only, one per connection, and answers each with a small JSON object.
 *
 * It owns its sockets so that it can do what a general-purpose HTTP client cannot: write each line of a body
 * as the caller produces it, and see an answer the server sends before the body ends.
 */
final class SocketTransport implements Transport
{
    private const PACKAGE = 'iq-stream/iq-stream-php';

    /** Printable ASCII without spaces: a token can never break out of its header. */
    private const TOKEN = '/^[!-~]+$/D';

    private static ?string $userAgent = null;

    /**
     * @param float $connectTimeout seconds to connect, TLS handshake included
     * @param float $writeTimeout seconds a write may wait for a server that stopped reading
     */
    public function __construct(
        private readonly ServerUrl $server,
        private readonly TlsOptions $tls = new TlsOptions(),
        private readonly float $connectTimeout = 5.0,
        private readonly float $writeTimeout = 30.0,
    ) {
        if ($connectTimeout <= 0 || $writeTimeout <= 0) {
            throw new InvalidArgumentException('Timeouts are positive numbers of seconds.');
        }
    }

    public function open(StreamId $stream, #[SensitiveParameter] string $token, ?int $continues = null): OpenRequest
    {
        $head = $this->head($stream, $token, $continues, 'Transfer-Encoding: chunked');
        $connection = Connection::open($this->server, $this->tls, $this->connectTimeout);
        $connection->send($head, Connection::deadline($this->writeTimeout));

        return new SocketRequest($connection, $this->writeTimeout);
    }

    public function post(
        StreamId $stream,
        #[SensitiveParameter]
        string $token,
        string $body,
        float $timeout,
        ?int $continues = null,
    ): Answer {
        $head = $this->head($stream, $token, $continues, 'Content-Length: ' . strlen($body));
        $deadline = Connection::deadline($timeout);
        $connection = Connection::open($this->server, $this->tls, min($timeout, $this->connectTimeout));
        // When the server answers before it reads the body, as it does to a refusal, the answer is read below.
        $connection->send($head . $body, $deadline);
        $answer = $connection->receive($deadline);
        $connection->close();

        return $answer;
    }

    private function head(StreamId $stream, #[SensitiveParameter] string $token, ?int $continues, string $framing): string
    {
        if (preg_match(self::TOKEN, $token) !== 1) {
            throw new InvalidArgumentException('Invalid token: printable ASCII characters without spaces.');
        }
        if ($continues !== null && $continues < 0) {
            throw new InvalidArgumentException('Invalid Last-Event-ID: a lastEventId the server answered, 0 or more.');
        }

        $lines = [
            "POST {$this->server->streamPath($stream)} HTTP/1.1",
            "Host: {$this->server->authority()}",
            "Authorization: Bearer {$token}",
            'Content-Type: application/x-ndjson',
            $framing,
            'User-Agent: ' . $this->userAgent(),
            // A stream's request is held for as long as the answer takes: its connection is never reused.
            'Connection: close',
        ];
        if ($continues !== null) {
            $lines[] = "Last-Event-ID: {$continues}";
        }

        return implode("\r\n", $lines) . "\r\n\r\n";
    }

    private function userAgent(): string
    {
        if (self::$userAgent === null) {
            $version = class_exists(InstalledVersions::class) && InstalledVersions::isInstalled(self::PACKAGE)
                ? InstalledVersions::getPrettyVersion(self::PACKAGE)
                : null;
            self::$userAgent = 'iq-stream-php/' . ($version ?? '0');
        }

        return self::$userAgent;
    }
}
