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

    /**
     * @return array<string, array{string, int}>
     */
    public static function integerValues(): array
    {
        return [
            'zero fraction' => ['3.0', 3],
            'exponent' => ['1e2', 100],
            'negative' => ['-7', -7],
        ];
    }

    #[DataProvider('integerValues')]
    public function testIntegerFlagAcceptsJsonSchemaIntegers(string $json, int $expected): void
    {
        $details = $this->provider(self::raw($json))->resolveIntegerValue('flag', 1);

        $this->assertSame($expected, $details->getValue());
        $this->assertNull($details->getError());
    }

    public function testResolvesObject(): void
    {
        $details = $this->provider(self::success(['color' => 'blue', 'sizes' => [1, 2], 'nested' => ['a' => null]]))->resolveObjectValue('flag', []);

        $this->assertSame(['color' => 'blue', 'sizes' => [1, 2], 'nested' => ['a' => null]], $details->getValue());
        $this->assertNull($details->getError());
    }

    public function testResolvesEmptyObject(): void
    {
        $details = $this->provider(self::raw('{}'))->resolveObjectValue('flag', ['default' => true]);

        $this->assertSame([], $details->getValue());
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
            'float beyond integer range' => ['resolveIntegerValue', 1e300, 1],
            'boolean for integer' => ['resolveIntegerValue', true, 1],
            'numeric string for integer' => ['resolveIntegerValue', '3', 1],
            'string for boolean' => ['resolveBooleanValue', 'true', false],
            'integer for string' => ['resolveStringValue', 1, 'x'],
            'string for float' => ['resolveFloatValue', '1.5', 0.5],
            'string for object' => ['resolveObjectValue', 'x', []],
            'array for object' => ['resolveObjectValue', [1, 2], ['default' => true]],
            'object for string' => ['resolveStringValue', ['a' => 1], 'x'],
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

    public function testIntegerBeyondRangeIsTypeMismatch(): void
    {
        // json_decode() returns 2^63 as a float.
        $details = $this->provider(self::raw('9223372036854775808'))->resolveIntegerValue('flag', 1);

        $this->assertSame(1, $details->getValue());
        $this->assertError($details, ErrorCode::TYPE_MISMATCH());
    }

    public function testTypeMismatchKeepsMetadata(): void
    {
        $details = $this->provider(self::json(200, ['key' => 'flag', 'value' => ['a' => 1], 'reason' => 'STATIC', 'metadata' => ['team' => 'web']]))
            ->resolveBooleanValue('flag', false);

        $this->assertError($details, ErrorCode::TYPE_MISMATCH(), 'Flag "flag" resolved to array, expected boolean');
        $this->assertSame(['team' => 'web'], $details->getMetadata());
    }

    /**
     * @return array<string, array{string, ErrorCode}>
     */
    public static function evaluationErrorCodes(): array
    {
        return [
            'PARSE_ERROR' => ['PARSE_ERROR', ErrorCode::PARSE_ERROR()],
            'PROVIDER_NOT_READY' => ['PROVIDER_NOT_READY', ErrorCode::PROVIDER_NOT_READY()],
            'FLAG_NOT_FOUND' => ['FLAG_NOT_FOUND', ErrorCode::FLAG_NOT_FOUND()],
            'TYPE_MISMATCH' => ['TYPE_MISMATCH', ErrorCode::TYPE_MISMATCH()],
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

    public function testBadRequestKeepsMetadata(): void
    {
        $details = $this->provider(self::json(400, ['key' => 'flag', 'errorCode' => 'INVALID_CONTEXT', 'metadata' => ['set' => 'prod', 'nested' => ['x' => 1]]]))
            ->resolveBooleanValue('flag', true);

        $this->assertError($details, ErrorCode::INVALID_CONTEXT(), 'Flag evaluation failed (HTTP 400)');
        $this->assertSame(['set' => 'prod'], $details->getMetadata());
    }

    public function testBadRequestWithNonStringErrorCodeIsGeneral(): void
    {
        $details = $this->provider(self::json(400, ['key' => 'flag', 'errorCode' => 5, 'errorDetails' => 'bad']))->resolveBooleanValue('flag', true);

        $this->assertError($details, ErrorCode::GENERAL(), 'bad');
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

    public function testNotFoundIsAlwaysFlagNotFound(): void
    {
        $details = $this->provider(self::json(404, ['key' => 'flag', 'errorCode' => 'GENERAL', 'errorDetails' => 'gone']))->resolveIntegerValue('flag', 7);

        $this->assertError($details, ErrorCode::FLAG_NOT_FOUND(), 'gone');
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
     * @return array<string, array{Response, string}>
     */
    public static function unexpectedResponses(): array
    {
        return [
            '500 without body' => [new Response(500), 'Unexpected response from the OFREP service (HTTP 500)'],
            '502 with HTML body' => [new Response(502, [], '<html>Bad Gateway</html>'), 'Unexpected response from the OFREP service (HTTP 502)'],
            '201' => [self::success(true, 201), 'Unexpected response from the OFREP service (HTTP 201)'],
            '204' => [new Response(204), 'Unexpected response from the OFREP service (HTTP 204)'],
            '302' => [new Response(302, ['Location' => 'https://elsewhere.example.com']), 'Unexpected response from the OFREP service (HTTP 302)'],
        ];
    }

    #[DataProvider('unexpectedResponses')]
    public function testUnexpectedResponseIsGeneral(Response $response, string $message): void
    {
        $details = $this->provider($response)->resolveBooleanValue('flag', false);

        $this->assertFalse($details->getValue());
        $this->assertError($details, ErrorCode::GENERAL(), $message);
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
            'empty object' => ['{}'],
            'missing key' => ['{"value":true,"reason":"STATIC"}'],
            'key not a string' => ['{"key":1,"value":true,"reason":"STATIC"}'],
            'key for another flag' => ['{"key":"other","value":true,"reason":"STATIC"}'],
            'missing reason' => ['{"key":"flag","value":true}'],
            'null reason' => ['{"key":"flag","value":true,"reason":null}'],
            'reason not a string' => ['{"key":"flag","value":true,"reason":5}'],
            'variant not a string' => ['{"key":"flag","value":true,"reason":"STATIC","variant":1}'],
            'metadata not an object' => ['{"key":"flag","value":true,"reason":"STATIC","metadata":"x"}'],
            'metadata is an array' => ['{"key":"flag","value":true,"reason":"STATIC","metadata":["x"]}'],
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
        $details = $this->provider(self::json(200, ['key' => 'flag', 'errorCode' => 'TARGETING_KEY_MISSING', 'errorDetails' => 'no key', 'metadata' => ['m' => 1]]))
            ->resolveBooleanValue('flag', true);

        $this->assertTrue($details->getValue());
        $this->assertError($details, ErrorCode::TARGETING_KEY_MISSING(), 'no key');
        $this->assertSame(['m' => 1], $details->getMetadata());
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
        $provider = new OfrepProvider(new OfrepConfig('https://flags.example.com', httpClient: $http, bulkEvaluation: false));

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
        $provider = new OfrepProvider(new OfrepConfig('https://flags.example.com', httpClient: $http, bulkEvaluation: false));

        $details = $provider->resolveBooleanValue('flag', false);

        $this->assertTrue($details->getValue());
        $this->assertCount(1, $http->requests);
    }

    public function testBulkEvaluationResolvesEveryTypeFromOneRequest(): void
    {
        $flags = [
            ['key' => 'bool', 'value' => true, 'reason' => 'STATIC'],
            ['key' => 'int', 'value' => 3, 'reason' => 'STATIC'],
            ['key' => 'object', 'value' => ['a' => 1], 'reason' => 'STATIC'],
            ['key' => 'list', 'value' => [1, 2], 'reason' => 'STATIC'],
        ];
        $http = new RecordingHttpClient(self::json(200, ['flags' => $flags]));
        $provider = new OfrepProvider(new OfrepConfig('https://flags.example.com', httpClient: $http));

        $this->assertTrue($provider->resolveBooleanValue('bool', false)->getValue());
        $this->assertSame(3, $provider->resolveIntegerValue('int', 1)->getValue());
        $this->assertSame(['a' => 1], $provider->resolveObjectValue('object', [])->getValue());
        $this->assertError($provider->resolveObjectValue('list', []), ErrorCode::TYPE_MISMATCH());
        $this->assertError($provider->resolveStringValue('bool', 'x'), ErrorCode::TYPE_MISMATCH());
        $this->assertError($provider->resolveStringValue('missing', 'x'), ErrorCode::FLAG_NOT_FOUND());

        $this->assertCount(1, $http->requests);
    }

    public function testClearCacheFetchesFlagsAgain(): void
    {
        $http = new RecordingHttpClient(
            self::json(200, ['flags' => [['key' => 'flag', 'value' => true, 'reason' => 'STATIC']]]),
            self::json(200, ['flags' => [['key' => 'flag', 'value' => false, 'reason' => 'STATIC']]]),
        );
        $provider = new OfrepProvider(new OfrepConfig('https://flags.example.com', httpClient: $http));

        $this->assertTrue($provider->resolveBooleanValue('flag', false)->getValue());
        $this->assertTrue($provider->resolveBooleanValue('flag', false)->getValue());
        $provider->clearCache();
        $this->assertFalse($provider->resolveBooleanValue('flag', true)->getValue());

        $this->assertCount(2, $http->requests);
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
        $provider = new OfrepProvider(new OfrepConfig('https://flags.example.com', httpClient: $http, bulkEvaluation: false));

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
            bulkEvaluation: false,
        ));
    }

    private static function success(mixed $value, int $status = 200): Response
    {
        return self::json($status, ['key' => 'flag', 'value' => $value, 'reason' => 'STATIC']);
    }

    /**
     * A success response with a raw JSON value, for values json_encode() can't produce.
     */
    private static function raw(string $valueJson): Response
    {
        return new Response(200, [], '{"key":"flag","value":' . $valueJson . ',"reason":"STATIC"}');
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function json(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}
