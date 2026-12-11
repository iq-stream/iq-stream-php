<?php

declare(strict_types=1);

namespace IQStream\Tests\Support;

use IQStream\ServerUrl;
use IQStream\StreamId;
use IQStream\Transport\HttpResponse;
use RuntimeException;

use function explode;
use function fclose;
use function feof;
use function fread;
use function fwrite;
use function hrtime;
use function implode;
use function is_resource;
use function rawurlencode;
use function str_contains;
use function str_starts_with;
use function stream_select;
use function stream_set_blocking;
use function stream_socket_client;
use function substr;
use function trim;
use function stream_context_create;

use const STREAM_CLIENT_CONNECT;

/**
 * A browser's side of a stream, as far as the tests need it: `GET /<stream>`, then the SSE events until the
 * server ends the response.
 */
final class Subscriber
{
    private string $received = '';

    private bool $closed = false;

    /**
     * @param resource $socket
     */
    private function __construct(private readonly mixed $socket)
    {
    }

    /**
     * Subscribes, and returns once the server has answered the request's head. Over HTTP/1.1, also from a server
     * with HTTP/2 on: without ALPN, the server keeps to HTTP/1.1.
     */
    public static function connect(ServerUrl $server, StreamId $stream, string $token, ?string $caFile = null): self
    {
        $context = stream_context_create(['ssl' => ['cafile' => $caFile, 'peer_name' => $server->peerName()]]);
        $socket = stream_socket_client($server->socketAddress(), $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw new RuntimeException("Cannot subscribe: {$errstr}");
        }
        fwrite($socket, implode("\r\n", [
            "GET {$server->streamPath($stream)}?token=" . rawurlencode($token) . ' HTTP/1.1',
            "Host: {$server->authority()}",
            'Accept: text/event-stream',
            'Connection: close',
        ]) . "\r\n\r\n");
        stream_set_blocking($socket, false);

        $subscriber = new self($socket);
        $subscriber->readUntil(2.0, static fn (string $bytes): bool => str_contains($bytes, "\r\n\r\n"));

        return $subscriber;
    }

    /**
     * Waits until a frame with `$data` has arrived: the server holds it. events() still returns it.
     */
    public function waitFor(string $data, float $timeout = 5.0): void
    {
        $line = "data: {$data}\n";
        $this->readUntil($timeout, static fn (string $bytes): bool => str_contains($bytes, $line));
        if (!str_contains($this->received, $line)) {
            throw new RuntimeException("The server did not send the frame '{$data}' in time.");
        }
    }

    /**
     * The events of the stream, once the server has ended the response.
     *
     * @return list<array{event: string, data: string}>
     */
    public function events(float $timeout = 5.0): array
    {
        $response = null;
        $this->readUntil($timeout, function (string $bytes) use (&$response): bool {
            $response = HttpResponse::parse($bytes, $this->closed);

            return $response instanceof HttpResponse;
        });
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
        if (!$response instanceof HttpResponse) {
            throw new RuntimeException('The server did not end the subscription in time.');
        }

        $events = [];
        foreach (explode("\n\n", $response->body) as $block) {
            $event = 'message';
            $data = [];
            foreach (explode("\n", $block) as $line) {
                if (str_starts_with($line, 'event:')) {
                    $event = trim(substr($line, 6));
                } elseif (str_starts_with($line, 'data:')) {
                    $data[] = substr($line, str_starts_with($line, 'data: ') ? 6 : 5);
                }
            }
            if ($data !== []) {
                $events[] = ['event' => $event, 'data' => implode("\n", $data)];
            }
        }

        return $events;
    }

    /**
     * @param callable(string): bool $enough
     */
    private function readUntil(float $timeout, callable $enough): void
    {
        $deadline = hrtime(true) + (int) ($timeout * 1e9);
        while (!$enough($this->received) && !$this->closed && hrtime(true) < $deadline) {
            $read = [$this->socket];
            $none = null;
            if (stream_select($read, $none, $none, 0, 50_000) === 0) {
                continue;
            }
            $data = fread($this->socket, 65536);
            if ($data === false || ($data === '' && feof($this->socket))) {
                $this->closed = true;
                $enough($this->received);

                return;
            }
            $this->received .= $data;
        }
    }
}
