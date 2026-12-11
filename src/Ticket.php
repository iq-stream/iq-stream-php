<?php

declare(strict_types=1);

namespace IQStream;

use JsonSerializable;

/**
 * What a browser needs to subscribe to a stream.
 */
final class Ticket implements JsonSerializable
{
    /**
     * @param string $token the `sub` token
     * @param string $url the subscribe URL with the token in its query: ready for `new EventSource(url)`
     * @param int $expiresAt Unix seconds at which the token expires
     */
    public function __construct(
        public readonly StreamId $streamId,
        public readonly string $token,
        public readonly string $url,
        public readonly int $expiresAt,
    ) {
    }

    /**
     * The ticket as the browser client of `@iq-stream/iq-stream` reads it: camelCase keys.
     *
     * @return array{streamId: string, token: string, url: string, expiresAt: int}
     */
    public function toArray(): array
    {
        return ['streamId' => $this->streamId->value, 'token' => $this->token, 'url' => $this->url, 'expiresAt' => $this->expiresAt];
    }

    /**
     * @return array{streamId: string, token: string, url: string, expiresAt: int}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
