<?php

declare(strict_types=1);

namespace OpenFeature\Providers\Ofrep\Test\unit\internal;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OpenFeature\Providers\Ofrep\OfrepConfig;
use OpenFeature\Providers\Ofrep\Test\unit\RecordingHttpClient;
use OpenFeature\Providers\Ofrep\exception\InvalidConfigException;
use OpenFeature\Providers\Ofrep\exception\OfrepException;
use OpenFeature\Providers\Ofrep\exception\RateLimitedException;
use OpenFeature\Providers\Ofrep\internal\OfrepClient;
use OpenFeature\implementation\flags\Attributes;
use OpenFeature\implementation\flags\EvaluationContext;
use OpenFeature\interfaces\provider\ErrorCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

use function array_keys;
use function json_encode;

/**
 * Bulk evaluation, the default mode.
 */
class OfrepClientBulkTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private int $now = self::NOW;

    public function testIsTheDefaultMode(): void
    {
        $this->assertTrue((new OfrepConfig('https://flags.example.com'))->isBulkEvaluation());
    }

    public function testFetchesEveryFlagWithOneBulkRequest(): void
    {
        $http = new RecordingHttpClient(self::bulk());
        $client = $this->client($http, ['bearerToken' => 'secret']);

        $result = $client->evaluate('banner', new EvaluationContext('user-1', new Attributes(['plan' => 'pro'])));

        $this->assertTrue($result->value);
        $this->assertSame('TARGETING_MATCH', $result->reason);
        $this->assertSame('on', $result->variant);
        $this->assertSame(['team' => 'web'], $result->metadata);

        $request = $http->lastRequest();
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://flags.example.com/ofrep/v1/evaluate/flags', (string) $request->getUri());
        $this->assertSame('{"context":{"plan":"pro","targetingKey":"user-1"}}', (string) $request->getBody());
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertSame('Bearer secret', $request->getHeaderLine('Authorization'));
        $this->assertFalse($request->hasHeader('If-None-Match'));
    }

    public function testServesFlagsForTheSameContextFromTheCache(): void
    {
        $http = new RecordingHttpClient(self::bulk());
        $client = $this->client($http);
        $context = new EvaluationContext('user-1');

        $this->assertTrue($client->evaluate('banner', $context)->value);
        $this->assertSame('blue', $client->evaluate('theme', new EvaluationContext('user-1'))->value);
        $this->assertTrue($client->evaluate('banner', $context)->value);

        $this->assertCount(1, $http->requests);
    }

    public function testFetchesAgainForADifferentContext(): void
    {
        $http = new RecordingHttpClient(self::bulk(), self::bulk([self::flag('banner', false)]));
        $client = $this->client($http);

        $this->assertTrue($client->evaluate('banner', new EvaluationContext('user-1'))->value);
        $this->assertFalse($client->evaluate('banner', new EvaluationContext('user-2'))->value);
        $this->assertTrue($client->evaluate('banner', new EvaluationContext('user-1'))->value);

        $this->assertCount(2, $http->requests);
        $this->assertSame('{"context":{"targetingKey":"user-2"}}', (string) $http->requests[1]->getBody());
    }

    public function testFlagMissingFromTheResponseIsFlagNotFound(): void
    {
        $http = new RecordingHttpClient(self::bulk());
        $client = $this->client($http);

        $this->assertFailure(fn () => $client->evaluate('missing', null), ErrorCode::FLAG_NOT_FOUND(), 'Flag "missing" not found');
        $this->assertTrue($client->evaluate('banner', null)->value);
        $this->assertCount(1, $http->requests);
    }

    public function testFailureItemIsMappedToItsError(): void
    {
        $http = new RecordingHttpClient(self::bulk([
            ['key' => 'needs-key', 'errorCode' => 'TARGETING_KEY_MISSING', 'errorDetails' => 'no targeting key', 'metadata' => ['m' => 1]],
            ['key' => 'gone', 'errorCode' => 'FLAG_NOT_FOUND'],
        ]));
        $client = $this->client($http);

        try {
            $client->evaluate('needs-key', null);
            $this->fail('Expected OfrepException');
        } catch (OfrepException $e) {
            $this->assertSame(ErrorCode::TARGETING_KEY_MISSING()->getValue(), $e->getErrorCode()->getValue());
            $this->assertSame('no targeting key', $e->getMessage());
            $this->assertSame(['m' => 1], $e->getFlagMetadata());
        }
        $this->assertFailure(fn () => $client->evaluate('gone', null), ErrorCode::FLAG_NOT_FOUND());
    }

    public function testMalformedItemOnlyFailsItsOwnFlag(): void
    {
        $http = new RecordingHttpClient(self::bulk([
            ['key' => 'no-reason', 'value' => true],
            ['value' => true, 'reason' => 'STATIC'],
            'not an object',
            self::flag('ok', 'fine'),
        ]));
        $client = $this->client($http);

        $this->assertFailure(fn () => $client->evaluate('no-reason', null), ErrorCode::PARSE_ERROR(), 'reason is required');
        $this->assertSame('fine', $client->evaluate('ok', null)->value);
    }

    public function testCodeDefaultItemHasNoValue(): void
    {
        $http = new RecordingHttpClient(self::bulk([['key' => 'flag', 'reason' => 'DEFAULT']]));

        $result = $this->client($http)->evaluate('flag', null);

        $this->assertFalse($result->hasValue);
        $this->assertSame('DEFAULT', $result->reason);
    }

    /**
     * @return array<string, array{Response, ErrorCode, string}>
     */
    public static function failedBulkResponses(): array
    {
        return [
            '400 with errorCode' => [self::json(400, ['errorCode' => 'INVALID_CONTEXT', 'errorDetails' => 'plan must be a string']), ErrorCode::INVALID_CONTEXT(), 'plan must be a string'],
            '400 without body' => [new Response(400), ErrorCode::GENERAL(), 'Bulk flag evaluation failed (HTTP 400)'],
            '401' => [new Response(401), ErrorCode::GENERAL(), 'Unauthorized by the OFREP service (HTTP 401)'],
            '404' => [new Response(404), ErrorCode::GENERAL(), 'no bulk evaluation endpoint'],
            '500' => [self::json(500, ['errorDetails' => 'database down']), ErrorCode::GENERAL(), 'database down'],
            'unexpected 304' => [new Response(304), ErrorCode::GENERAL(), 'Unexpected response from the OFREP service (HTTP 304)'],
            'not json' => [new Response(200, [], '<html>'), ErrorCode::PARSE_ERROR(), 'flags is required'],
            'no flags' => [self::json(200, ['metadata' => ['v' => 1]]), ErrorCode::PARSE_ERROR(), 'flags is required'],
            'flags is an object' => [new Response(200, [], '{"flags":{"banner":true}}'), ErrorCode::PARSE_ERROR(), 'flags is required'],
        ];
    }

    #[DataProvider('failedBulkResponses')]
    public function testFailedBulkRequestIsCachedForTheContext(Response $response, ErrorCode $expectedCode, string $message): void
    {
        $http = new RecordingHttpClient($response);
        $client = $this->client($http);

        $this->assertFailure(fn () => $client->evaluate('banner', null), $expectedCode, $message);
        $this->assertFailure(fn () => $client->evaluate('theme', null), $expectedCode, $message);

        $this->assertCount(1, $http->requests);
    }

    public function testRateLimitIsNotCached(): void
    {
        $http = new RecordingHttpClient(new Response(429, ['Retry-After' => '30']), self::bulk());
        $client = $this->client($http);

        $this->expectRateLimited($client);
        $this->now = self::NOW + 29;
        $this->expectRateLimited($client);

        $this->now = self::NOW + 30;
        $this->assertTrue($client->evaluate('banner', null)->value);
        $this->assertCount(2, $http->requests);
    }

    public function testNetworkFailureIsNotCached(): void
    {
        $http = new RecordingHttpClient(new ConnectException('timed out', new Request('POST', 'https://flags.example.com')), self::bulk());
        $client = $this->client($http);

        $this->assertFailure(fn () => $client->evaluate('banner', null), ErrorCode::GENERAL(), 'OFREP request failed: timed out');
        $this->assertFailure(fn () => $client->evaluate('banner', null), ErrorCode::GENERAL(), 'Not calling the OFREP service');

        $this->now = self::NOW + 5;
        $this->assertTrue($client->evaluate('banner', null)->value);
        $this->assertCount(2, $http->requests);
    }

    public function testCacheIsKeptWithoutTtl(): void
    {
        $http = new RecordingHttpClient(self::bulk());
        $client = $this->client($http);

        $client->evaluate('banner', null);
        $this->now = self::NOW + 86_400;
        $client->evaluate('banner', null);

        $this->assertCount(1, $http->requests);
    }

    public function testClearCacheFetchesAgain(): void
    {
        $http = new RecordingHttpClient(self::bulk(), self::bulk([self::flag('banner', false)]));
        $client = $this->client($http);

        $this->assertTrue($client->evaluate('banner', null)->value);
        $client->clearCache();
        $this->assertFalse($client->evaluate('banner', null)->value);

        $this->assertCount(2, $http->requests);
        $this->assertFalse($http->requests[1]->hasHeader('If-None-Match'));
    }

    public function testClearCacheRetriesAFailedContext(): void
    {
        $http = new RecordingHttpClient(new Response(500), self::bulk());
        $client = $this->client($http);

        $this->assertFailure(fn () => $client->evaluate('banner', null), ErrorCode::GENERAL());
        $client->clearCache();

        $this->assertTrue($client->evaluate('banner', null)->value);
    }

    public function testExpiredEntryIsRevalidatedWithItsEtag(): void
    {
        $http = new RecordingHttpClient(self::bulk(etag: '"v1"'), new Response(304), self::bulk([self::flag('banner', false)], '"v2"'), new Response(304));
        $client = $this->client($http, ['cacheTtl' => 60]);

        $this->assertTrue($client->evaluate('banner', null)->value);

        $this->now = self::NOW + 59;
        $client->evaluate('banner', null);
        $this->assertCount(1, $http->requests);

        $this->now = self::NOW + 60;
        $this->assertTrue($client->evaluate('banner', null)->value);
        $this->assertSame('"v1"', $http->requests[1]->getHeaderLine('If-None-Match'));

        // The 304 restarted the TTL.
        $this->now = self::NOW + 119;
        $client->evaluate('banner', null);
        $this->assertCount(2, $http->requests);
        $this->now = self::NOW + 120;
        $this->assertFalse($client->evaluate('banner', null)->value);
        $this->assertSame('"v1"', $http->requests[2]->getHeaderLine('If-None-Match'));

        $this->now = self::NOW + 180;
        $this->assertFalse($client->evaluate('banner', null)->value);
        $this->assertSame('"v2"', $http->requests[3]->getHeaderLine('If-None-Match'));
    }

    public function testExpiredEntryWithoutEtagIsFetchedAgain(): void
    {
        $http = new RecordingHttpClient(self::bulk(), self::bulk([self::flag('banner', false)]));
        $client = $this->client($http, ['cacheTtl' => 60]);

        $client->evaluate('banner', null);
        $this->now = self::NOW + 60;

        $this->assertFalse($client->evaluate('banner', null)->value);
        $this->assertFalse($http->requests[1]->hasHeader('If-None-Match'));
    }

    public function testCacheEtagOverridesUserSetIfNoneMatch(): void
    {
        $http = new RecordingHttpClient(self::bulk(etag: '"v1"'), new Response(304));
        $client = $this->client($http, [
            'cacheTtl' => 60,
            'headers' => ['If-None-Match' => '"static"'],
            'headersFactory' => static fn (): array => ['if-none-match' => '"factory"'],
        ]);

        $client->evaluate('banner', null);
        $this->now = self::NOW + 60;
        $this->assertTrue($client->evaluate('banner', null)->value);

        // A 304 keeps the cached flags, so it must answer the cached entry's own ETag.
        $this->assertSame(['"v1"'], $http->requests[1]->getHeader('If-None-Match'));
    }

    public function testExpiredFailureIsRetried(): void
    {
        $http = new RecordingHttpClient(new Response(500), self::bulk());
        $client = $this->client($http, ['cacheTtl' => 60]);

        $this->assertFailure(fn () => $client->evaluate('banner', null), ErrorCode::GENERAL());
        $this->now = self::NOW + 60;

        $this->assertTrue($client->evaluate('banner', null)->value);
    }

    public function testExpiredEntriesAreDropped(): void
    {
        $http = new RecordingHttpClient(self::bulk(), self::bulk());
        $client = $this->client($http, ['cacheTtl' => 60]);

        $client->evaluate('banner', new EvaluationContext('user-1'));
        $this->now = self::NOW + 60;
        $client->evaluate('banner', new EvaluationContext('user-2'));

        $cache = (new ReflectionProperty(OfrepClient::class, 'bulkCache'))->getValue($client);
        $this->assertIsArray($cache);
        $this->assertSame(['{"context":{"targetingKey":"user-2"}}'], array_keys($cache));
    }

    public function testRejectsNegativeCacheTtl(): void
    {
        $this->expectException(InvalidConfigException::class);

        new OfrepConfig('https://flags.example.com', cacheTtl: -1);
    }

    private function expectRateLimited(OfrepClient $client): void
    {
        try {
            $client->evaluate('banner', null);
            $this->fail('Expected RateLimitedException');
        } catch (RateLimitedException $e) {
            $this->assertSame(self::NOW + 30, $e->getRetryAfter());
        }
    }

    private function assertFailure(callable $evaluate, ErrorCode $expectedCode, ?string $messageContains = null): void
    {
        try {
            $evaluate();
            $this->fail('Expected OfrepException');
        } catch (OfrepException $e) {
            $this->assertSame($expectedCode->getValue(), $e->getErrorCode()->getValue(), $e->getMessage());
            if ($messageContains !== null) {
                $this->assertStringContainsString($messageContains, $e->getMessage());
            }
        }
    }

    /**
     * @param array<string, mixed> $options Named {@see OfrepConfig} arguments; `httpClient` is always the recorder.
     */
    private function client(RecordingHttpClient $http, array $options = []): OfrepClient
    {
        return new OfrepClient(
            new OfrepConfig(...['baseUrl' => 'https://flags.example.com', ...$options, 'httpClient' => $http]),
            fn (): int => $this->now,
        );
    }

    /**
     * @param list<mixed>|null $flags
     */
    private static function bulk(?array $flags = null, ?string $etag = null): Response
    {
        $flags ??= [
            ['key' => 'banner', 'value' => true, 'reason' => 'TARGETING_MATCH', 'variant' => 'on', 'metadata' => ['team' => 'web']],
            self::flag('theme', 'blue'),
        ];

        return new Response(200, $etag === null ? [] : ['ETag' => $etag], (string) json_encode(['flags' => $flags]));
    }

    /**
     * @return array<string, mixed>
     */
    private static function flag(string $key, mixed $value): array
    {
        return ['key' => $key, 'value' => $value, 'reason' => 'STATIC'];
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function json(int $status, array $body): Response
    {
        return new Response($status, [], (string) json_encode($body));
    }
}
