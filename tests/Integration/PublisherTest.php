<?php

declare(strict_types=1);

namespace IQStream\Tests\Integration;

use IQStream\Exceptions\IQError;
use IQStream\Frame;
use IQStream\IQClient;
use IQStream\Outcome;
use IQStream\PublisherOptions;
use IQStream\Scope;
use IQStream\ServerUrl;
use IQStream\StreamId;
use IQStream\Tests\Support\Subscriber;
use IQStream\Transport\TlsOptions;

use function str_repeat;
use function usleep;
use function array_key_last;

/**
 * The publisher against the real server: what a browser receives, and what the server's own limits do to it.
 */
final class PublisherTest extends IntegrationTestCase
{
    public function testPublishesAnAnswerToABrowserThatSubscribedWithItsTicket(): void
    {
        $client = $this->client($this->server());
        $ticket = $client->ticket();
        $subscriber = Subscriber::connect($client->url, $ticket->streamId, $ticket->token);

        $publisher = $client->publisher($ticket->streamId);
        $this->assertTrue($publisher->send('Hello', 'token'));
        $this->assertTrue($publisher->send(' world', 'token'));
        $result = $publisher->close();

        $this->assertSame(200, $result->status);
        $this->assertSame(2, $result->lastEventId);
        $this->assertSame(Outcome::End, $result->outcome);
        $this->assertSame(1, $publisher->requests());
        $this->assertSame([
            ['event' => 'token', 'data' => 'Hello'],
            ['event' => 'token', 'data' => ' world'],
            ['event' => 'iq:end', 'data' => '{"lastEventId":2}'],
        ], $subscriber->events());
    }

    public function testContinuesTheStreamAfterASilenceLongerThanTheReadTimeout(): void
    {
        $client = $this->client($this->shortServer());
        $stream = StreamId::random();
        $subscriber = $this->subscribe($client, $stream);

        $publisher = $client->publisher($stream);
        $publisher->send('before the tool call');
        // The server lets go of a silent request 2 s after its last byte, checked once a second.
        usleep(3_500_000);
        $this->assertTrue($publisher->send('after it'));
        $result = $publisher->close();

        $this->assertSame(2, $publisher->requests());
        $this->assertSame(Outcome::End, $result->outcome);
        $this->assertSame([
            ['event' => 'message', 'data' => 'before the tool call'],
            ['event' => 'message', 'data' => 'after it'],
            ['event' => 'iq:end', 'data' => '{"lastEventId":2}'],
        ], $subscriber->events());
    }

    public function testAFrameOverTheAppsLimitFailsTheStreamForItsSubscribers(): void
    {
        // The client's limit is the server's default; this server's is 1 KiB.
        $client = $this->client($this->shortServer());
        $stream = StreamId::random();
        $subscriber = $this->subscribe($client, $stream);

        $publisher = $client->publisher($stream);
        $publisher->send('fits');
        // The server's answer comes a moment after the line: at the latest, close() meets it.
        $error = $this->thrown(static function () use ($publisher): void {
            $publisher->send(str_repeat('x', 2048));
            $publisher->close();
        });

        $this->assertSame(413, $error->status);
        $this->assertSame('frame_too_large', $error->errorCode);
        $events = $subscriber->events();
        $this->assertSame(['event' => 'message', 'data' => 'fits'], $events[0]);
        $this->assertSame('iq:fail', $events[1]['event']);
    }

    public function testAStreamOverTheServersLimitIsClosedByTheServer(): void
    {
        $client = $this->client($this->shortServer());
        $stream = StreamId::random();
        $subscriber = $this->subscribe($client, $stream);

        $publisher = $client->publisher($stream);
        // 8 KiB, charged at more than each line's size: the server closes the stream before the tenth. Its answer
        // reaches the publisher a moment later, at the latest in close().
        $error = $this->thrown(static function () use ($publisher): void {
            for ($frame = 0; $frame < 12; $frame++) {
                $publisher->send(str_repeat('y', 900));
            }
            $publisher->close();
        });

        $this->assertSame(413, $error->status);
        $this->assertSame('stream_too_large', $error->errorCode);
        $events = $subscriber->events();
        $this->assertSame('iq:fail', $events[array_key_last($events)]['event']);
    }

    public function testAnotherProcessClosesAStreamItsPublisherLeftOpen(): void
    {
        $client = $this->client($this->server());
        $stream = StreamId::random();
        $subscriber = $this->subscribe($client, $stream);
        $publisher = $client->publisher($stream);
        $publisher->send('partial');
        // closeStream() goes over a connection of its own, which can reach the server before the publisher's
        // request does: the frame is the server's once a subscriber has it.
        $subscriber->waitFor('partial');
        $publisher->abort();

        $result = $client->closeStream($stream);

        $this->assertTrue($result->closed);
        $this->assertSame(Outcome::Fail, $result->outcome);
        $this->assertSame([
            ['event' => 'message', 'data' => 'partial'],
            ['event' => 'iq:fail', 'data' => '{"reason":"publisher","lastEventId":1}'],
        ], $subscriber->events());
    }

    public function testAReservedStreamWaitsForItsPublisher(): void
    {
        $client = $this->client($this->server());
        $stream = StreamId::random();

        $reserved = $client->reserve($stream);
        $result = $client->publish($stream, [new Frame('queued run', 'token')]);

        $this->assertSame(0, $reserved->lastEventId);
        $this->assertFalse($reserved->closed);
        $this->assertSame(1, $result->lastEventId);
        $this->assertSame(Outcome::End, $result->outcome);
    }

    public function testPublishesOverHttpsToAServerWithHttp2On(): void
    {
        $server = $this->tlsServer();
        $caFile = $this->certificate()->certificateFile;
        $client = new IQClient($server, $this->credentials(), options: new PublisherOptions(minOpen: 0), tls: new TlsOptions(caFile: $caFile));
        $stream = StreamId::random();
        $subscriber = Subscriber::connect($server, $stream, $client->token(Scope::Subscribe, $stream), $caFile);

        $result = $client->publish($stream, ['Hello', ' world']);

        $this->assertSame(Outcome::End, $result->outcome);
        $this->assertCount(3, $subscriber->events());
    }

    private function client(ServerUrl $server): IQClient
    {
        return new IQClient($server, $this->credentials(), options: new PublisherOptions(minOpen: 0));
    }

    /** The error a call throws, which fails the test when it throws none. */
    private function thrown(callable $call): IQError
    {
        try {
            $call();
        } catch (IQError $error) {
            return $error;
        }

        $this->fail('No IQError was thrown.');
    }

    private function subscribe(IQClient $client, StreamId $stream): Subscriber
    {
        return Subscriber::connect($client->url, $stream, $client->token(Scope::Subscribe, $stream));
    }
}
