<?php

declare(strict_types=1);

namespace IQStream\Tests\Support;

use IQStream\ServerUrl;
use RuntimeException;

use function array_key_exists;
use function file_get_contents;
use function getenv;
use function is_resource;
use function preg_match;
use function proc_close;
use function proc_open;
use function register_shutdown_function;
use function stream_context_create;
use function stream_get_contents;
use function trim;
use function usleep;

/**
 * The real servers the integration tests publish to, started from the server's Docker image: each is the one
 * its environment variable names, else a container of its own on a free port, removed when the tests end.
 *
 *   IQ_STREAM_TEST_IMAGE      the image (default ghcr.io/iq-stream/iq-stream:1), such as one built from the
 *                             server's Dockerfile to test unreleased behaviour
 *   IQ_STREAM_TEST_URL        a running server with the default settings, instead of a container
 *   IQ_STREAM_TEST_SHORT_URL  a running server with SHORT_SETTINGS, instead of a container
 *   IQ_STREAM_TEST_DOCKER_HOST  where the containers' ports are reached (default 127.0.0.1): host.docker.internal
 *                             when the tests themselves run in a container, as in Sail or a devcontainer
 */
final class TestServers
{
    public const APP_KEY = 'demo-app';

    public const APP_SECRET = 'test-app-secret-0123456789abcdef0123';

    /** The image CI tests against: the latest 1.x release. */
    private const IMAGE = 'ghcr.io/iq-stream/iq-stream:1';

    /** Short timeouts and small limits, as the JS and Python clients test with. */
    private const SHORT_SETTINGS = [
        'PUBLISH_READ_TIMEOUT_MS' => '2000',
        'STREAM_IDLE_TIMEOUT_MS' => '6000',
        'PENDING_TIMEOUT_MS' => '5000',
        'RETRY_MS' => '500',
        'RETENTION_MS' => '8000',
        'MAX_FRAME_BYTES' => '1024',
        'MAX_STREAM_BYTES' => '8192',
    ];

    /** @var array<string, ServerUrl|RuntimeException> each server, or why it could not be had */
    private static array $servers = [];

    /** @var list<string> */
    private static array $containers = [];

    private static ?SelfSignedCertificate $certificate = null;

    /** A server with the default settings. */
    public static function default(): ServerUrl
    {
        return self::server('default', 'IQ_STREAM_TEST_URL', []);
    }

    /** A server with short timeouts and small limits: a 2 s read timeout, 1 KiB frames, 8 KiB streams. */
    public static function short(): ServerUrl
    {
        return self::server('short', 'IQ_STREAM_TEST_SHORT_URL', self::SHORT_SETTINGS);
    }

    /**
     * A server that answers HTTPS and HTTP/2 itself, as in production, with the certificate of certificate().
     * Always a container of its own, since its certificate is made here.
     */
    public static function tls(): ServerUrl
    {
        return self::once('tls', static fn (): ServerUrl => self::start(
            ['TLS_CERT_FILE' => '/certs/certificate.pem', 'TLS_KEY_FILE' => '/certs/key.pem', 'HTTP2' => '1'],
            self::certificate()->directory,
        ));
    }

    public static function certificate(): SelfSignedCertificate
    {
        return self::$certificate ??= new SelfSignedCertificate();
    }

    /**
     * @param array<string, string> $settings
     */
    private static function server(string $name, string $variable, array $settings): ServerUrl
    {
        return self::once($name, static function () use ($variable, $settings): ServerUrl {
            $url = getenv($variable);
            if ($url === false || $url === '') {
                return self::start($settings);
            }

            $server = ServerUrl::parse($url);
            if (!self::healthy($server)) {
                throw new RuntimeException("{$variable} names {$server}, which does not answer /healthz.");
            }

            return $server;
        });
    }

    /**
     * Gets a server the first time it is asked for, and the same server, or the same failure, every time after:
     * a server that could not start is not started again for each test.
     *
     * @param callable(): ServerUrl $get
     */
    private static function once(string $name, callable $get): ServerUrl
    {
        if (!array_key_exists($name, self::$servers)) {
            try {
                self::$servers[$name] = $get();
            } catch (RuntimeException $failure) {
                self::$servers[$name] = $failure;
            }
        }

        $server = self::$servers[$name];
        if ($server instanceof RuntimeException) {
            throw $server;
        }

        return $server;
    }

    /**
     * @param array<string, string> $settings
     */
    private static function start(array $settings, ?string $certificates = null): ServerUrl
    {
        $image = getenv('IQ_STREAM_TEST_IMAGE');
        $command = ['docker', 'run', '-d', '--rm', '--label', 'iq-stream-php-test', '-p', '127.0.0.1::8080'];
        foreach (['APP_KEY' => self::APP_KEY, 'APP_SECRET' => self::APP_SECRET] + $settings as $variable => $value) {
            $command[] = '-e';
            $command[] = "{$variable}={$value}";
        }
        if ($certificates !== null) {
            $command[] = '-v';
            $command[] = "{$certificates}:/certs:ro";
        }
        $command[] = $image === false || $image === '' ? self::IMAGE : $image;

        $container = self::docker($command, 'run');
        if (self::$containers === []) {
            register_shutdown_function(static function (): void {
                try {
                    self::docker(['docker', 'rm', '-f', ...self::$containers], 'rm');
                } catch (RuntimeException) {
                    // Labelled iq-stream-php-test, a container left behind is easy to find.
                }
            });
        }
        self::$containers[] = $container;

        $address = self::docker(['docker', 'port', $container, '8080/tcp'], 'port');
        if (preg_match('/^127\.0\.0\.1:(\d+)$/m', $address, $match) !== 1) {
            throw new RuntimeException("docker port gave no local address: {$address}");
        }
        $host = getenv('IQ_STREAM_TEST_DOCKER_HOST');
        $host = $host === false || $host === '' ? '127.0.0.1' : $host;
        $server = ServerUrl::parse(($certificates !== null ? 'https' : 'http') . "://{$host}:{$match[1]}");

        for ($attempt = 0; $attempt < 100; $attempt++) {
            if (self::healthy($server)) {
                return $server;
            }
            usleep(200_000);
        }

        throw new RuntimeException("The server in container {$container} never answered /healthz.");
    }

    private static function healthy(ServerUrl $server): bool
    {
        $context = stream_context_create([
            'http' => ['timeout' => 1.0, 'ignore_errors' => true],
            'ssl' => ['cafile' => self::$certificate?->certificateFile, 'peer_name' => $server->peerName()],
        ]);

        return @file_get_contents("{$server}/healthz", false, $context) === '{"status":"ok"}';
    }

    /**
     * Runs a docker command and returns its output. Its error says what Docker said, never the command line,
     * which carries the app secret.
     *
     * @param list<string> $command
     */
    private static function docker(array $command, string $what): string
    {
        $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new DockerUnavailable('Docker is needed to start the servers the integration tests run against.');
        }
        $output = trim((string) stream_get_contents($pipes[1]));
        $error = trim((string) stream_get_contents($pipes[2]));
        $status = proc_close($process);
        if ($status === 127) {
            throw new DockerUnavailable('Docker is needed to start the servers the integration tests run against.');
        }
        if ($status !== 0) {
            throw new RuntimeException("docker {$what} failed: " . ($error !== '' ? $error : 'is Docker installed and running?'));
        }

        return $output;
    }
}
