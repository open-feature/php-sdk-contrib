<?php

declare(strict_types=1);

namespace OpenFeature\Providers\Ofrep\Test\unit\internal;

use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use OpenFeature\Providers\Ofrep\OfrepConfig;
use OpenFeature\Providers\Ofrep\Test\unit\RecordingHttpClient;
use OpenFeature\Providers\Ofrep\exception\OfrepException;
use OpenFeature\Providers\Ofrep\exception\RateLimitedException;
use OpenFeature\Providers\Ofrep\internal\OfrepClient;
use OpenFeature\implementation\flags\Attributes;
use OpenFeature\implementation\flags\EvaluationContext;
use OpenFeature\interfaces\provider\ErrorCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use ReflectionProperty;
use RuntimeException;

use function gmdate;
use function json_decode;
use function json_encode;

use const DATE_RFC3339;
use const NAN;
use const PHP_INT_MAX;

class OfrepClientTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private int $now = self::NOW;

    public function testBuildsEvaluationRequest(): void
    {
        $http = new RecordingHttpClient(new Response(200, [], '{"key":"my flag/x","value":true,"reason":"STATIC"}'));
        $client = $this->client($http, ['baseUrl' => 'https://flags.example.com/api/']);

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

    public function testContextKeepsListsAndDateTimeOffsets(): void
    {
        $http = new RecordingHttpClient(self::ok());

        $this->client($http)->evaluate('flag', new EvaluationContext(null, new Attributes([
            'tags' => ['beta', 'internal'],
            'seenAt' => new DateTimeImmutable('2026-01-02T03:04:05', new DateTimeZone('America/Toronto')),
        ])));

        $this->assertSame(
            '{"context":{"tags":["beta","internal"],"seenAt":"2026-01-02T03:04:05.000-05:00"}}',
            (string) $http->lastRequest()->getBody(),
        );
    }

    /**
     * @return array<string, array{EvaluationContext, array<string, mixed>}>
     */
    public static function targetingKeys(): array
    {
        return [
            'empty key is sent as is' => [new EvaluationContext(''), ['targetingKey' => '']],
            'context key wins over attribute' => [
                new EvaluationContext('from-context', new Attributes(['targetingKey' => 'from-attribute'])),
                ['targetingKey' => 'from-context'],
            ],
            'attribute used when there is no context key' => [
                new EvaluationContext(null, new Attributes(['targetingKey' => 'from-attribute'])),
                ['targetingKey' => 'from-attribute'],
            ],
            'context key replaces a non-string attribute' => [
                new EvaluationContext('from-context', new Attributes(['targetingKey' => 42])),
                ['targetingKey' => 'from-context'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $expectedContext
     */
    #[DataProvider('targetingKeys')]
    public function testTargetingKey(EvaluationContext $context, array $expectedContext): void
    {
        $http = new RecordingHttpClient(self::ok());

        $this->client($http)->evaluate('flag', $context);

        $this->assertSame(['context' => $expectedContext], json_decode((string) $http->lastRequest()->getBody(), true));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function nonStringTargetingKeyAttributes(): array
    {
        return ['integer' => [42], 'null' => [null], 'list' => [['user-1']]];
    }

    #[DataProvider('nonStringTargetingKeyAttributes')]
    public function testNonStringTargetingKeyAttributeIsInvalidContext(mixed $value): void
    {
        // OFREP requires targetingKey to be a string.
        $http = new RecordingHttpClient();

        $this->assertFailure(
            fn () => $this->client($http)->evaluate('flag', new EvaluationContext(null, new Attributes(['targetingKey' => $value]))),
            ErrorCode::INVALID_CONTEXT(),
            'targetingKey',
        );
        $this->assertCount(0, $http->requests);
    }

    public function testSelfReferencingContextIsInvalidContext(): void
    {
        $http = new RecordingHttpClient();
        $attributes = ['name' => 'loop'];
        $attributes['self'] = &$attributes;

        $this->assertFailure(
            fn () => $this->client($http)->evaluate('flag', new EvaluationContext('user-1', new Attributes(['nested' => $attributes]))),
            ErrorCode::INVALID_CONTEXT(),
            'Maximum stack depth exceeded',
        );
        $this->assertCount(0, $http->requests);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unencodableAttributes(): array
    {
        return [
            'NAN' => [NAN],
            'invalid UTF-8' => ["\xB1\x31"],
        ];
    }

    #[DataProvider('unencodableAttributes')]
    public function testUnencodableContextIsInvalidContext(mixed $value): void
    {
        $http = new RecordingHttpClient();

        $this->assertFailure(
            fn () => $this->client($http)->evaluate('flag', new EvaluationContext('user-1', new Attributes(['bad' => $value]))),
            ErrorCode::INVALID_CONTEXT(),
        );
        $this->assertCount(0, $http->requests);
    }

    public function testDefaultClientUsesConfiguredTimeout(): void
    {
        foreach ([[new OfrepConfig('https://flags.example.com'), 10.0], [new OfrepConfig('https://flags.example.com', timeout: 2.5), 2.5]] as [$config, $expected]) {
            $httpClient = (new ReflectionProperty(OfrepClient::class, 'httpClient'))->getValue(new OfrepClient($config));

            $this->assertInstanceOf(GuzzleClient::class, $httpClient);
            $this->assertSame($expected, $httpClient->getConfig('timeout'));
            $this->assertSame($expected, $httpClient->getConfig('connect_timeout'));
        }
    }

    public function testUsesCustomRequestAndStreamFactories(): void
    {
        $requestFactory = $this->createMock(RequestFactoryInterface::class);
        $requestFactory->expects($this->once())
            ->method('createRequest')
            ->with('POST', 'https://flags.example.com/ofrep/v1/evaluate/flags/flag')
            ->willReturn(new Request('POST', 'https://flags.example.com/ofrep/v1/evaluate/flags/flag'));
        $streamFactory = $this->createMock(StreamFactoryInterface::class);
        $streamFactory->expects($this->once())
            ->method('createStream')
            ->with('{"context":{}}')
            ->willReturn(Utils::streamFor('{"context":{}}'));
        $http = new RecordingHttpClient(self::ok());

        $this->client($http, ['requestFactory' => $requestFactory, 'streamFactory' => $streamFactory])->evaluate('flag', null);

        $this->assertCount(1, $http->requests);
    }

    public function testCredentialsOverrideStaticHeadersCaseInsensitively(): void
    {
        $http = new RecordingHttpClient(self::ok());

        $this->client($http, [
            'headers' => ['authorization' => 'Basic abc', 'x-api-key' => 'old'],
            'bearerToken' => 'secret-token',
            'apiKey' => 'secret-key',
        ])->evaluate('flag', null);

        $this->assertSame(['Bearer secret-token'], $http->lastRequest()->getHeader('Authorization'));
        $this->assertSame(['secret-key'], $http->lastRequest()->getHeader('X-API-Key'));
    }

    public function testFactoryHeadersOverrideStaticHeadersCaseInsensitively(): void
    {
        $http = new RecordingHttpClient(self::ok());
        $client = $this->client($http, [
            'headers' => ['authorization' => 'Bearer static', 'X-Static' => 'kept'],
            'headersFactory' => static fn (): array => ['Authorization' => 'Bearer rotated'],
        ]);

        $client->evaluate('flag', null);

        $request = $http->lastRequest();
        $this->assertSame(['Bearer rotated'], $request->getHeader('Authorization'));
        $this->assertSame('kept', $request->getHeaderLine('X-Static'));
    }

    public function testFactoryHeadersOverrideCaseVariantStaticHeaders(): void
    {
        $http = new RecordingHttpClient(self::ok());

        $this->client($http, [
            'headers' => ['X-Token' => 'static', 'x-token' => 'static-lowercase'],
            'headersFactory' => static fn (): array => ['X-Token' => 'rotated'],
        ])->evaluate('flag', null);

        $this->assertSame(['rotated'], $http->lastRequest()->getHeader('X-Token'));
    }

    public function testHeadersFactoryIsCalledForEveryRequest(): void
    {
        $calls = 0;
        $http = new RecordingHttpClient(self::ok(), self::ok());
        $client = $this->client($http, [
            'headersFactory' => static function () use (&$calls): array {
                $calls++;

                return ['Authorization' => 'Bearer token-' . $calls];
            },
        ]);

        $client->evaluate('flag', null);
        $client->evaluate('flag', null);

        $this->assertSame('Bearer token-1', $http->requests[0]->getHeaderLine('Authorization'));
        $this->assertSame('Bearer token-2', $http->requests[1]->getHeaderLine('Authorization'));
    }

    public function testFailingHeadersFactoryIsGeneralError(): void
    {
        $http = new RecordingHttpClient();
        $client = $this->client($http, [
            'headersFactory' => static fn (): array => throw new RuntimeException('vault unavailable'),
        ]);

        $this->assertFailure(fn () => $client->evaluate('flag', null), ErrorCode::GENERAL(), 'vault unavailable');
        $this->assertCount(0, $http->requests);
    }

    /**
     * @return array<string, array{callable}>
     */
    public static function invalidHeadersFactories(): array
    {
        return [
            'non-string value' => [static fn (): array => ['X-Number' => 42]],
            'list' => [static fn (): array => ['Bearer token']],
            'empty name' => [static fn (): array => ['' => 'value']],
            'not an array' => [static fn (): string => 'Authorization: Bearer token'],
        ];
    }

    #[DataProvider('invalidHeadersFactories')]
    public function testInvalidHeadersFactoryResultIsGeneralError(callable $factory): void
    {
        $http = new RecordingHttpClient();
        $client = $this->client($http, ['headersFactory' => $factory]);

        $this->assertFailure(fn () => $client->evaluate('flag', null), ErrorCode::GENERAL(), 'Headers factory must return an array of string headers');
        $this->assertCount(0, $http->requests);
    }

    public function testEmptyFlagKeyIsRejectedWithoutRequest(): void
    {
        // An empty key would hit the bulk endpoint.
        $http = new RecordingHttpClient();

        $this->assertFailure(fn () => $this->client($http)->evaluate('', null), ErrorCode::FLAG_NOT_FOUND());
        $this->assertCount(0, $http->requests);
    }

    public function testRetryAfterSecondsBlocksRequestsUntilExpiry(): void
    {
        $http = new RecordingHttpClient(new Response(429, ['Retry-After' => '30']), self::ok());
        $client = $this->client($http);

        $this->assertRateLimited($client, self::NOW + 30);

        $this->now = self::NOW + 29;
        $this->assertRateLimited($client, self::NOW + 30);
        $this->assertCount(1, $http->requests);

        $this->now = self::NOW + 30;
        $client->evaluate('flag', null);
        $this->assertCount(2, $http->requests);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function retryAfterDates(): array
    {
        return [
            'RFC 3339 UTC' => [gmdate('Y-m-d\TH:i:s\Z', self::NOW + 120), self::NOW + 120],
            'RFC 3339 offset' => [gmdate('Y-m-d\TH:i:s', self::NOW + 120 + 7200) . '+02:00', self::NOW + 120],
            'RFC 3339 fractional seconds round up' => [gmdate('Y-m-d\TH:i:s', self::NOW + 120) . '.25Z', self::NOW + 121],
            'HTTP-date' => [gmdate('D, d M Y H:i:s \G\M\T', self::NOW + 120), self::NOW + 120],
        ];
    }

    #[DataProvider('retryAfterDates')]
    public function testRetryAfterDate(string $header, int $expected): void
    {
        $http = new RecordingHttpClient(new Response(429, ['Retry-After' => $header]));
        $client = $this->client($http);

        $this->assertRateLimited($client, $expected);

        $this->now = $expected - 1;
        $this->assertRateLimited($client, $expected);
        $this->assertCount(1, $http->requests);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidRetryAfterValues(): array
    {
        // strtotime() would accept all of these.
        return [
            'word' => ['soon'],
            'weekday' => ['Monday'],
            'relative date' => ['tomorrow'],
            'relative time' => ['5 minutes'],
            'negative number' => ['-5'],
            'fraction' => ['1.5'],
            'RFC 3339 invalid day' => ['2027-02-30T00:00:00Z'],
            'RFC 3339 invalid hour' => ['2027-01-01T24:00:00Z'],
            'RFC 3339 without offset' => ['2027-01-01T00:00:00'],
            'HTTP-date invalid day' => ['Sun, 31 Feb 2027 00:00:00 GMT'],
        ];
    }

    #[DataProvider('invalidRetryAfterValues')]
    public function testInvalidRetryAfterDoesNotBlock(string $header): void
    {
        $http = new RecordingHttpClient(new Response(429, ['Retry-After' => $header]), self::ok());
        $client = $this->client($http);

        $this->assertRateLimited($client, null);
        $client->evaluate('flag', null);

        $this->assertCount(2, $http->requests);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function expiredRetryAfterValues(): array
    {
        return [
            'zero seconds' => ['0'],
            'date in the past' => [gmdate('D, d M Y H:i:s \G\M\T', self::NOW - 60)],
        ];
    }

    #[DataProvider('expiredRetryAfterValues')]
    public function testExpiredRetryAfterDoesNotBlock(string $header): void
    {
        $http = new RecordingHttpClient(new Response(429, ['Retry-After' => $header]), self::ok());
        $client = $this->client($http);

        $this->assertRateLimited($client);
        $client->evaluate('flag', null);

        $this->assertCount(2, $http->requests);
    }

    public function testHugeRetryAfterIsClamped(): void
    {
        $http = new RecordingHttpClient(new Response(429, ['Retry-After' => '99999999999999999999']));
        $client = $this->client($http);

        $this->assertRateLimited($client, PHP_INT_MAX);
        $this->assertRateLimited($client, PHP_INT_MAX);
        $this->assertCount(1, $http->requests);
    }

    public function testRateLimitWithoutRetryAfterDoesNotBlock(): void
    {
        $http = new RecordingHttpClient(new Response(429), self::ok());
        $client = $this->client($http);

        $this->assertRateLimited($client, null);
        $client->evaluate('flag', null);

        $this->assertCount(2, $http->requests);
    }

    public function testRateLimitWithoutRetryAfterClearsExpiredBlock(): void
    {
        $http = new RecordingHttpClient(new Response(429, ['Retry-After' => '30']), new Response(429), self::ok());
        $client = $this->client($http);

        $this->assertRateLimited($client, self::NOW + 30);
        $this->now = self::NOW + 30;
        $this->assertRateLimited($client, null);
        $client->evaluate('flag', null);

        $this->assertCount(3, $http->requests);
    }

    public function testNetworkFailureStopsRequestsDuringBackoff(): void
    {
        $http = new RecordingHttpClient(self::connectionRefused(), self::ok());
        $client = $this->client($http);

        $this->assertFailure(fn () => $client->evaluate('flag', null), ErrorCode::GENERAL(), 'OFREP request failed: connection refused');

        $this->now = self::NOW + 4;
        $this->assertFailure(fn () => $client->evaluate('other-flag', null), ErrorCode::GENERAL(), 'Not calling the OFREP service until ' . gmdate(DATE_RFC3339, self::NOW + 5));
        $this->assertCount(1, $http->requests);

        $this->now = self::NOW + 5;
        $client->evaluate('flag', null);
        $this->assertCount(2, $http->requests);
    }

    public function testCustomNetworkErrorBackoff(): void
    {
        $http = new RecordingHttpClient(self::connectionRefused(), self::ok());
        $client = $this->client($http, ['networkErrorBackoff' => 2]);

        $this->assertFailure(fn () => $client->evaluate('flag', null), ErrorCode::GENERAL());
        $this->now = self::NOW + 1;
        $this->assertFailure(fn () => $client->evaluate('flag', null), ErrorCode::GENERAL(), 'Not calling the OFREP service');

        $this->now = self::NOW + 2;
        $client->evaluate('flag', null);
        $this->assertCount(2, $http->requests);
    }

    public function testZeroNetworkErrorBackoffDisablesIt(): void
    {
        $http = new RecordingHttpClient(self::connectionRefused(), self::connectionRefused());
        $client = $this->client($http, ['networkErrorBackoff' => 0]);

        $this->assertFailure(fn () => $client->evaluate('flag', null), ErrorCode::GENERAL(), 'OFREP request failed');
        $this->assertFailure(fn () => $client->evaluate('flag', null), ErrorCode::GENERAL(), 'OFREP request failed');

        $this->assertCount(2, $http->requests);
    }

    public function testClientErrorThatIsNotANetworkFailureDoesNotBackOff(): void
    {
        // e.g. a PSR-18 RequestExceptionInterface.
        $error = new class ('invalid request') extends RuntimeException implements ClientExceptionInterface {
        };
        $http = new RecordingHttpClient($error, self::ok());
        $client = $this->client($http);

        $this->assertFailure(fn () => $client->evaluate('flag', null), ErrorCode::GENERAL(), 'OFREP request failed: invalid request');
        $client->evaluate('flag', null);

        $this->assertCount(2, $http->requests);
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

    public function testCodeDefaultWithoutOptionalFields(): void
    {
        $http = new RecordingHttpClient(new Response(200, [], '{"key":"flag","reason":"DEFAULT"}'));

        $result = $this->client($http)->evaluate('flag', null);

        $this->assertFalse($result->hasValue);
        $this->assertSame('DEFAULT', $result->reason);
        $this->assertNull($result->variant);
        $this->assertSame([], $result->metadata);
    }

    public function testNullOptionalFieldsAreTreatedAsAbsent(): void
    {
        $http = new RecordingHttpClient(new Response(200, [], '{"key":"flag","value":true,"reason":"STATIC","variant":null,"metadata":null}'));

        $result = $this->client($http)->evaluate('flag', null);

        $this->assertNull($result->variant);
        $this->assertSame([], $result->metadata);
    }

    private function assertRateLimited(OfrepClient $client, int | false | null $expectedRetryAfter = false): void
    {
        try {
            $client->evaluate('flag', null);
            $this->fail('Expected RateLimitedException');
        } catch (RateLimitedException $e) {
            $this->assertSame(ErrorCode::GENERAL()->getValue(), $e->getErrorCode()->getValue());
            if ($expectedRetryAfter !== false) {
                $this->assertSame($expectedRetryAfter, $e->getRetryAfter());
            }
        }
    }

    private function assertFailure(callable $evaluate, ErrorCode $expectedCode, ?string $messageContains = null): void
    {
        try {
            $evaluate();
            $this->fail('Expected OfrepException');
        } catch (OfrepException $e) {
            $this->assertSame($expectedCode->getValue(), $e->getErrorCode()->getValue());
            if ($messageContains !== null) {
                $this->assertStringContainsString($messageContains, $e->getMessage());
            }
        }
    }

    /**
     * Builds a client in single-flag mode. Bulk mode is tested in {@see OfrepClientBulkTest}.
     *
     * @param array<string, mixed> $options Named {@see OfrepConfig} arguments; `httpClient` is always the recorder.
     */
    private function client(RecordingHttpClient $http, array $options = []): OfrepClient
    {
        return new OfrepClient(
            new OfrepConfig(...['baseUrl' => 'https://flags.example.com', 'bulkEvaluation' => false, ...$options, 'httpClient' => $http]),
            fn (): int => $this->now,
        );
    }

    private static function connectionRefused(): ConnectException
    {
        return new ConnectException('connection refused', new Request('POST', 'https://flags.example.com'));
    }

    private static function ok(): Response
    {
        return new Response(200, [], '{"key":"flag","value":true,"reason":"STATIC"}');
    }
}
