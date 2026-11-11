<?php

declare(strict_types=1);

namespace OpenFeature\Providers\Ofrep\Test\unit\internal;

use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Psr7\Response;
use OpenFeature\Providers\Ofrep\OfrepConfig;
use OpenFeature\Providers\Ofrep\Test\unit\RecordingHttpClient;
use OpenFeature\Providers\Ofrep\exception\OfrepException;
use OpenFeature\Providers\Ofrep\exception\RateLimitedException;
use OpenFeature\Providers\Ofrep\internal\OfrepClient;
use OpenFeature\implementation\flags\Attributes;
use OpenFeature\implementation\flags\EvaluationContext;
use OpenFeature\interfaces\provider\ErrorCode;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function gmdate;
use function json_encode;

use const NAN;

class OfrepClientTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private int $now = self::NOW;

    public function testBuildsEvaluationRequest(): void
    {
        $http = new RecordingHttpClient(self::ok());
        $client = $this->client($http, new OfrepConfig('https://flags.example.com/api/'));

        $client->evaluate('my flag/x', new EvaluationContext('user-1', new Attributes([
            'email' => 'user@example.com',
            'ratio' => 1.0,
            'createdAt' => new DateTimeImmutable('2026-01-02T03:04:05.678', new DateTimeZone('UTC')),
            'nested' => ['since' => new DateTimeImmutable('2025-06-07T00:00:00', new DateTimeZone('UTC'))],
        ])));

        $request = $http->lastRequest();
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://flags.example.com/api/ofrep/v1/evaluate/flags/my%20flag%2Fx', (string) $request->getUri());
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertSame('application/json', $request->getHeaderLine('Accept'));
        $this->assertSame(
            '{"context":{"email":"user@example.com","ratio":1.0,"createdAt":"2026-01-02T03:04:05.678+00:00","nested":{"since":"2025-06-07T00:00:00.000+00:00"},"targetingKey":"user-1"}}',
            (string) $request->getBody(),
        );
    }

    public function testEmptyAndNullContextsEncodeAsEmptyObject(): void
    {
        $http = new RecordingHttpClient(self::ok(), self::ok());
        $client = $this->client($http);

        $client->evaluate('flag', null);
        $this->assertSame('{"context":{}}', (string) $http->requests[0]->getBody());

        $client->evaluate('flag', new EvaluationContext());
        $this->assertSame('{"context":{}}', (string) $http->requests[1]->getBody());
    }

    public function testUnencodableContextIsInvalidContext(): void
    {
        $http = new RecordingHttpClient();
        $client = $this->client($http);

        try {
            $client->evaluate('flag', new EvaluationContext('user-1', new Attributes(['bad' => NAN])));
            $this->fail('Expected OfrepException');
        } catch (OfrepException $e) {
            $this->assertSame(ErrorCode::INVALID_CONTEXT()->getValue(), $e->getErrorCode()->getValue());
        }

        $this->assertCount(0, $http->requests);
    }

    public function testFactoryHeadersOverrideStaticHeadersCaseInsensitively(): void
    {
        $http = new RecordingHttpClient(self::ok());
        $client = $this->client($http, new OfrepConfig(
            'https://flags.example.com',
            headers: ['authorization' => 'Bearer static', 'X-Static' => 'kept'],
            headersFactory: static fn (): array => ['Authorization' => 'Bearer rotated'],
        ));

        $client->evaluate('flag', null);

        $request = $http->lastRequest();
        $this->assertSame(['Bearer rotated'], $request->getHeader('Authorization'));
        $this->assertSame('kept', $request->getHeaderLine('X-Static'));
    }

    public function testFailingHeadersFactoryIsGeneralError(): void
    {
        $http = new RecordingHttpClient();
        $client = $this->client($http, new OfrepConfig(
            'https://flags.example.com',
            headersFactory: static fn (): array => throw new RuntimeException('vault unavailable'),
        ));

        try {
            $client->evaluate('flag', null);
            $this->fail('Expected OfrepException');
        } catch (OfrepException $e) {
            $this->assertSame(ErrorCode::GENERAL()->getValue(), $e->getErrorCode()->getValue());
            $this->assertStringContainsString('vault unavailable', $e->getMessage());
        }

        $this->assertCount(0, $http->requests);
    }

    public function testInvalidHeadersFactoryResultIsGeneralError(): void
    {
        $client = $this->client(new RecordingHttpClient(), new OfrepConfig(
            'https://flags.example.com',
            headersFactory: static fn (): array => ['X-Number' => 42],
        ));

        $this->expectException(OfrepException::class);
        $this->expectExceptionMessage('Headers factory must return an array of string headers');

        $client->evaluate('flag', null);
    }

    public function testEmptyFlagKeyIsRejectedWithoutRequest(): void
    {
        $http = new RecordingHttpClient();

        try {
            $this->client($http)->evaluate('', null);
            $this->fail('Expected OfrepException');
        } catch (OfrepException $e) {
            $this->assertSame(ErrorCode::FLAG_NOT_FOUND()->getValue(), $e->getErrorCode()->getValue());
        }

        $this->assertCount(0, $http->requests);
    }

    public function testRetryAfterSecondsBlocksRequestsUntilExpiry(): void
    {
        $http = new RecordingHttpClient(new Response(429, ['Retry-After' => '30']), self::ok());
        $client = $this->client($http);

        $this->assertRateLimited($client, self::NOW + 30);

        $this->now = self::NOW + 29;
        $this->assertRateLimited($client, self::NOW + 30);
        $this->assertCount(1, $http->requests, 'No request is sent while rate limited');

        $this->now = self::NOW + 30;
        $client->evaluate('flag', null);
        $this->assertCount(2, $http->requests, 'Requests resume once Retry-After has passed');
    }

    public function testRetryAfterHttpDate(): void
    {
        $retryAt = self::NOW + 120;
        $http = new RecordingHttpClient(new Response(429, ['Retry-After' => gmdate('D, d M Y H:i:s \G\M\T', $retryAt)]));
        $client = $this->client($http);

        $this->assertRateLimited($client, $retryAt);

        $this->now = $retryAt - 1;
        $this->assertRateLimited($client, $retryAt);
        $this->assertCount(1, $http->requests);
    }

    public function testRateLimitWithoutRetryAfterDoesNotBlock(): void
    {
        $http = new RecordingHttpClient(new Response(429), new Response(429, ['Retry-After' => 'soon']), self::ok());
        $client = $this->client($http);

        $this->assertRateLimited($client, null);
        $this->assertRateLimited($client, null);
        $client->evaluate('flag', null);

        $this->assertCount(3, $http->requests);
    }

    public function testParsesSuccessResponse(): void
    {
        $http = new RecordingHttpClient(new Response(200, [], (string) json_encode([
            'key' => 'flag',
            'value' => ['a' => 1],
            'reason' => 'TARGETING_MATCH',
            'variant' => 'on',
            'metadata' => ['team' => 'web', 'version' => 3, 'beta' => true, 'weight' => 0.5, 'nested' => ['x' => 1], 'none' => null],
        ])));

        $result = $this->client($http)->evaluate('flag', null);

        $this->assertTrue($result->hasValue);
        $this->assertSame(['a' => 1], $result->value);
        $this->assertSame('TARGETING_MATCH', $result->reason);
        $this->assertSame('on', $result->variant);
        $this->assertSame(['team' => 'web', 'version' => 3, 'beta' => true, 'weight' => 0.5], $result->metadata);
    }

    public function testSuccessWithoutValueOrOptionalFields(): void
    {
        $http = new RecordingHttpClient(new Response(200, [], '{"key":"flag"}'));

        $result = $this->client($http)->evaluate('flag', null);

        $this->assertFalse($result->hasValue);
        $this->assertSame('UNKNOWN', $result->reason);
        $this->assertNull($result->variant);
        $this->assertSame([], $result->metadata);
    }

    private function assertRateLimited(OfrepClient $client, ?int $expectedRetryAfter): void
    {
        try {
            $client->evaluate('flag', null);
            $this->fail('Expected RateLimitedException');
        } catch (RateLimitedException $e) {
            $this->assertSame(ErrorCode::GENERAL()->getValue(), $e->getErrorCode()->getValue());
            $this->assertSame($expectedRetryAfter, $e->getRetryAfter());
        }
    }

    private function client(RecordingHttpClient $http, ?OfrepConfig $config = null): OfrepClient
    {
        $config ??= new OfrepConfig('https://flags.example.com');

        return new OfrepClient(
            new OfrepConfig(
                $config->getBaseUrl(),
                $config->getHeaders(),
                $config->getHeadersFactory(),
                httpClient: $http,
            ),
            fn (): int => $this->now,
        );
    }

    private static function ok(): Response
    {
        return new Response(200, [], '{"key":"flag","value":true,"reason":"STATIC"}');
    }
}
