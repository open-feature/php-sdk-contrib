<?php

declare(strict_types=1);

namespace OpenFeature\Providers\Ofrep\Test\unit;

use GuzzleHttp\Psr7\Response;
use OpenFeature\Providers\Ofrep\OfrepConfig;
use OpenFeature\Providers\Ofrep\OfrepProvider;
use OpenFeature\implementation\flags\EvaluationContext;
use OpenFeature\interfaces\provider\ErrorCode;
use OpenFeature\interfaces\provider\Reason;
use OpenFeature\interfaces\provider\ResolutionDetails;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

use function json_encode;

class OfrepProviderTest extends TestCase
{
    public function testMetadataName(): void
    {
        $provider = new OfrepProvider(new OfrepConfig('https://flags.example.com'));

        $this->assertSame('OpenFeature Remote Evaluation Protocol Provider', $provider->getMetadata()->getName());
    }

    public function testResolvesBoolean(): void
    {
        $provider = $this->provider(self::json(200, [
            'key' => 'flag',
            'value' => true,
            'reason' => 'TARGETING_MATCH',
            'variant' => 'on',
            'metadata' => ['team' => 'web', 'nested' => ['dropped' => true]],
        ]));

        $details = $provider->resolveBooleanValue('flag', false, new EvaluationContext('user-1'));

        $this->assertTrue($details->getValue());
        $this->assertSame('TARGETING_MATCH', $details->getReason());
        $this->assertSame('on', $details->getVariant());
        $this->assertSame(['team' => 'web'], $details->getMetadata());
        $this->assertNull($details->getError());
    }

    public function testResolvesString(): void
    {
        $details = $this->provider(self::success('blue'))->resolveStringValue('flag', 'red');

        $this->assertSame('blue', $details->getValue());
        $this->assertSame('STATIC', $details->getReason());
        $this->assertNull($details->getError());
    }

    public function testResolvesInteger(): void
    {
        $details = $this->provider(self::success(42))->resolveIntegerValue('flag', 1);

        $this->assertSame(42, $details->getValue());
        $this->assertNull($details->getError());
    }

    public function testResolvesFloat(): void
    {
        $details = $this->provider(self::success(0.25))->resolveFloatValue('flag', 1.5);

        $this->assertSame(0.25, $details->getValue());
        $this->assertNull($details->getError());
    }

    public function testFloatFlagAcceptsWholeNumber(): void
    {
        $details = $this->provider(self::success(3))->resolveFloatValue('flag', 1.5);

        $this->assertSame(3.0, $details->getValue());
        $this->assertNull($details->getError());
    }

    public function testResolvesObject(): void
    {
        $details = $this->provider(self::success(['color' => 'blue', 'sizes' => [1, 2]]))->resolveObjectValue('flag', []);

        $this->assertSame(['color' => 'blue', 'sizes' => [1, 2]], $details->getValue());
        $this->assertNull($details->getError());
    }

    public function testCodeDefaultFlagReturnsDefaultWithoutError(): void
    {
        $provider = $this->provider(self::json(200, ['key' => 'flag', 'reason' => 'DEFAULT', 'variant' => 'fallback', 'metadata' => ['m' => 1]]));

        $details = $provider->resolveStringValue('flag', 'code-default');

        $this->assertSame('code-default', $details->getValue());
        $this->assertSame('DEFAULT', $details->getReason());
        $this->assertSame('fallback', $details->getVariant());
        $this->assertSame(['m' => 1], $details->getMetadata());
        $this->assertNull($details->getError());
    }

    /**
     * @return array<string, array{string, mixed, bool|string|int|float|mixed[]}>
     */
    public static function typeMismatches(): array
    {
        return [
            'float for integer' => ['resolveIntegerValue', 3.5, 1],
            'numeric string for integer' => ['resolveIntegerValue', '3', 1],
            'string for boolean' => ['resolveBooleanValue', 'true', false],
            'integer for string' => ['resolveStringValue', 1, 'x'],
            'string for float' => ['resolveFloatValue', '1.5', 0.5],
            'string for object' => ['resolveObjectValue', 'x', []],
            'null value' => ['resolveBooleanValue', null, false],
        ];
    }

    /**
     * @param bool|string|int|float|mixed[] $default
     */
    #[DataProvider('typeMismatches')]
    public function testTypeMismatchReturnsDefault(string $method, mixed $value, bool | string | int | float | array $default): void
    {
        $provider = $this->provider(self::success($value));

        /** @var ResolutionDetails $details */
        $details = $provider->$method('flag', $default);

        $this->assertSame($default, $details->getValue());
        $this->assertError($details, ErrorCode::TYPE_MISMATCH());
    }

    /**
     * @return array<string, array{string, ErrorCode}>
     */
    public static function evaluationErrorCodes(): array
    {
        return [
            'PARSE_ERROR' => ['PARSE_ERROR', ErrorCode::PARSE_ERROR()],
            'TARGETING_KEY_MISSING' => ['TARGETING_KEY_MISSING', ErrorCode::TARGETING_KEY_MISSING()],
            'INVALID_CONTEXT' => ['INVALID_CONTEXT', ErrorCode::INVALID_CONTEXT()],
            'GENERAL' => ['GENERAL', ErrorCode::GENERAL()],
            'unknown' => ['SOMETHING_NEW', ErrorCode::GENERAL()],
        ];
    }

    #[DataProvider('evaluationErrorCodes')]
    public function testBadRequestMapsErrorCode(string $errorCode, ErrorCode $expected): void
    {
        $provider = $this->provider(self::json(400, ['key' => 'flag', 'errorCode' => $errorCode, 'errorDetails' => 'details from server']));

        $details = $provider->resolveBooleanValue('flag', true);

        $this->assertTrue($details->getValue());
        $this->assertError($details, $expected, 'details from server');
    }

    public function testBadRequestWithoutBodyIsGeneral(): void
    {
        $details = $this->provider(new Response(400, [], 'oops'))->resolveBooleanValue('flag', true);

        $this->assertError($details, ErrorCode::GENERAL(), 'Flag evaluation failed (HTTP 400)');
    }

    /**
     * @return array<string, array{int}>
     */
    public static function unauthorizedStatuses(): array
    {
        return ['401' => [401], '403' => [403]];
    }

    #[DataProvider('unauthorizedStatuses')]
    public function testUnauthorizedIsGeneral(int $status): void
    {
        $details = $this->provider(new Response($status))->resolveStringValue('flag', 'default');

        $this->assertSame('default', $details->getValue());
        $this->assertError($details, ErrorCode::GENERAL(), "Unauthorized by the OFREP service (HTTP $status)");
    }

    public function testNotFoundUsesServerDetailsAndMetadata(): void
    {
        $provider = $this->provider(self::json(404, [
            'key' => 'flag',
            'errorCode' => 'FLAG_NOT_FOUND',
            'errorDetails' => 'flag "flag" does not exist',
            'metadata' => ['set' => 'prod'],
        ]));

        $details = $provider->resolveIntegerValue('flag', 7);

        $this->assertSame(7, $details->getValue());
        $this->assertError($details, ErrorCode::FLAG_NOT_FOUND(), 'flag "flag" does not exist');
        $this->assertSame(['set' => 'prod'], $details->getMetadata());
    }

    public function testNotFoundWithoutBody(): void
    {
        $details = $this->provider(new Response(404))->resolveIntegerValue('flag', 7);

        $this->assertError($details, ErrorCode::FLAG_NOT_FOUND(), 'Flag "flag" not found');
    }

    public function testServerErrorIsGeneral(): void
    {
        $details = $this->provider(self::json(500, ['errorDetails' => 'database down']))->resolveFloatValue('flag', 1.5);

        $this->assertSame(1.5, $details->getValue());
        $this->assertError($details, ErrorCode::GENERAL(), 'Unexpected response from the OFREP service (HTTP 500): database down');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unparseableSuccessBodies(): array
    {
        return [
            'not json' => ['<html>'],
            'empty' => [''],
            'json list' => ['[1,2]'],
            'json scalar' => ['true'],
            'reason not a string' => ['{"key":"flag","value":true,"reason":5}'],
            'variant not a string' => ['{"key":"flag","value":true,"reason":"STATIC","variant":1}'],
            'metadata not an object' => ['{"key":"flag","value":true,"reason":"STATIC","metadata":"x"}'],
        ];
    }

    #[DataProvider('unparseableSuccessBodies')]
    public function testUnparseableSuccessIsParseError(string $body): void
    {
        $details = $this->provider(new Response(200, [], $body))->resolveBooleanValue('flag', true);

        $this->assertTrue($details->getValue());
        $this->assertError($details, ErrorCode::PARSE_ERROR());
    }

    public function testSuccessStatusWithErrorCodeIsTreatedAsFailure(): void
    {
        $details = $this->provider(self::json(200, ['key' => 'flag', 'errorCode' => 'TARGETING_KEY_MISSING']))
            ->resolveBooleanValue('flag', true);

        $this->assertError($details, ErrorCode::TARGETING_KEY_MISSING());
    }

    public function testNetworkErrorIsGeneral(): void
    {
        $exception = new class ('connection refused') extends RuntimeException implements ClientExceptionInterface {
        };

        $details = $this->provider($exception)->resolveBooleanValue('flag', true);

        $this->assertTrue($details->getValue());
        $this->assertError($details, ErrorCode::GENERAL(), 'OFREP request failed: connection refused');
    }

    public function testRateLimitedRequestsAreNotSentAgain(): void
    {
        $http = new RecordingHttpClient(new Response(429, ['Retry-After' => '3600']));
        $provider = new OfrepProvider(new OfrepConfig('https://flags.example.com', httpClient: $http));

        $first = $provider->resolveBooleanValue('flag', true);
        $second = $provider->resolveStringValue('other-flag', 'default');

        $this->assertError($first, ErrorCode::GENERAL(), 'Rate limited by the OFREP service until');
        $this->assertSame('default', $second->getValue());
        $this->assertError($second, ErrorCode::GENERAL(), 'Rate limited by the OFREP service until');
        $this->assertCount(1, $http->requests);
    }

    public function testDoesNotRequireTargetingKey(): void
    {
        $http = new RecordingHttpClient(self::success(true));
        $provider = new OfrepProvider(new OfrepConfig('https://flags.example.com', httpClient: $http));

        $details = $provider->resolveBooleanValue('flag', false);

        $this->assertTrue($details->getValue());
        $this->assertCount(1, $http->requests);
    }

    public function testUnexpectedExceptionIsGeneral(): void
    {
        // Not a ClientExceptionInterface, e.g. a misbehaving custom client.
        $http = new class implements ClientInterface {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw new RuntimeException('boom');
            }
        };
        $provider = new OfrepProvider(new OfrepConfig('https://flags.example.com', httpClient: $http));

        $details = $provider->resolveBooleanValue('flag', true);

        $this->assertTrue($details->getValue());
        $this->assertError($details, ErrorCode::GENERAL(), 'An error occurred while evaluating the flag: boom');
    }

    private function assertError(ResolutionDetails $details, ErrorCode $expectedCode, ?string $messageContains = null): void
    {
        $error = $details->getError();
        $this->assertNotNull($error, 'Expected a resolution error');
        $this->assertSame($expectedCode->getValue(), $error->getResolutionErrorCode()->getValue());
        $this->assertSame(Reason::ERROR, $details->getReason());
        if ($messageContains !== null) {
            $this->assertStringContainsString($messageContains, (string) $error->getResolutionErrorMessage());
        }
    }

    private function provider(Response | ClientExceptionInterface $response): OfrepProvider
    {
        return new OfrepProvider(new OfrepConfig(
            'https://flags.example.com',
            httpClient: new RecordingHttpClient($response),
        ));
    }

    private static function success(mixed $value): Response
    {
        return self::json(200, ['key' => 'flag', 'value' => $value, 'reason' => 'STATIC']);
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function json(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}
