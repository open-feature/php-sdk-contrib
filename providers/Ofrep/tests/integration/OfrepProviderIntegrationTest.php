<?php

declare(strict_types=1);

namespace OpenFeature\Providers\Ofrep\Test\integration;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OpenFeature\OpenFeatureAPI;
use OpenFeature\Providers\Ofrep\OfrepConfig;
use OpenFeature\Providers\Ofrep\OfrepProvider;
use OpenFeature\implementation\flags\Attributes;
use OpenFeature\implementation\flags\EvaluationContext;
use OpenFeature\interfaces\flags\Client;
use OpenFeature\interfaces\provider\ErrorCode;
use OpenFeature\interfaces\provider\Reason;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

use function gmdate;
use function json_decode;
use function json_encode;
use function time;

/**
 * Runs the provider through the OpenFeature SDK and a real Guzzle stack with a mocked network.
 */
class OfrepProviderIntegrationTest extends TestCase
{
    /** @var array<int, array{request: RequestInterface}> */
    private array $history = [];

    public function testEvaluatesFlagThroughSdk(): void
    {
        $client = $this->sdkClient(new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'key' => 'new-checkout',
            'value' => true,
            'reason' => 'TARGETING_MATCH',
            'variant' => 'enabled',
            'metadata' => ['flagSetId' => 'checkout'],
        ])));

        $details = $client->getBooleanDetails(
            'new-checkout',
            false,
            new EvaluationContext('user-123', new Attributes(['email' => 'user@example.com'])),
        );

        $this->assertTrue($details->getValue());
        $this->assertSame('TARGETING_MATCH', $details->getReason());
        $this->assertSame('enabled', $details->getVariant());
        $this->assertSame(['flagSetId' => 'checkout'], $details->getMetadata());
        $this->assertNull($details->getError());

        $this->assertCount(1, $this->history);
        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://flags.example.com/ofrep/v1/evaluate/flags/new-checkout', (string) $request->getUri());
        $this->assertSame('Bearer secret', $request->getHeaderLine('Authorization'));
        $this->assertSame('api-key', $request->getHeaderLine('X-API-Key'));
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertSame('integration', $request->getHeaderLine('X-Request-Source'));
        $this->assertSame(
            ['context' => ['email' => 'user@example.com', 'targetingKey' => 'user-123']],
            json_decode((string) $request->getBody(), true),
        );
    }

    public function testObjectFlagThroughSdk(): void
    {
        $client = $this->sdkClient(new Response(200, [], '{"key":"theme","value":{"primary":"#fff","sizes":[1,2]},"reason":"STATIC"}'));

        $this->assertSame(['primary' => '#fff', 'sizes' => [1, 2]], $client->getObjectValue('theme', []));
    }

    public function testFlagNotFoundThroughSdk(): void
    {
        $client = $this->sdkClient(new Response(404, [], '{"key":"missing","errorCode":"FLAG_NOT_FOUND","errorDetails":"no such flag"}'));

        $details = $client->getStringDetails('missing', 'fallback');

        $this->assertSame('fallback', $details->getValue());
        $this->assertSame(Reason::ERROR, $details->getReason());
        $this->assertSame(ErrorCode::FLAG_NOT_FOUND()->getValue(), $details->getError()?->getResolutionErrorCode()->getValue());
    }

    public function testConnectionFailureReturnsDefaultAndStopsFurtherRequests(): void
    {
        $client = $this->sdkClient(new ConnectException('Connection refused', new Request('POST', 'https://flags.example.com')));

        $details = $client->getIntegerDetails('limit', 10);
        $this->assertSame(10, $details->getValue());
        $this->assertSame(ErrorCode::GENERAL()->getValue(), $details->getError()?->getResolutionErrorCode()->getValue());

        $this->assertSame('fallback', $client->getStringValue('banner', 'fallback'));
        $this->assertCount(1, $this->history);
    }

    public function testRateLimitStopsFurtherRequests(): void
    {
        $client = $this->sdkClient(new Response(429, ['Retry-After' => '120']));

        $this->assertFalse($client->getBooleanValue('flag', false));
        $this->assertFalse($client->getBooleanValue('flag', false));

        $this->assertCount(1, $this->history);
    }

    public function testRateLimitWithSpecDateTimeStopsFurtherRequests(): void
    {
        $client = $this->sdkClient(new Response(429, ['Retry-After' => gmdate('Y-m-d\\TH:i:s\\Z', time() + 3600)]));

        $details = $client->getBooleanDetails('flag', false);
        $this->assertFalse($client->getBooleanValue('other-flag', false));

        $this->assertStringContainsString('Rate limited by the OFREP service until', (string) $details->getError()?->getResolutionErrorMessage());
        $this->assertCount(1, $this->history);
    }

    public function testBulkEvaluationThroughSdk(): void
    {
        $flags = [
            ['key' => 'new-checkout', 'value' => true, 'reason' => 'TARGETING_MATCH', 'variant' => 'enabled'],
            ['key' => 'theme', 'value' => ['primary' => '#fff'], 'reason' => 'STATIC'],
            ['key' => 'needs-key', 'errorCode' => 'TARGETING_KEY_MISSING'],
        ];
        $client = $this->sdkClientWith(true, new Response(200, ['ETag' => '"v1"'], (string) json_encode(['flags' => $flags])));
        $client->setEvaluationContext(new EvaluationContext('user-123'));

        $details = $client->getBooleanDetails('new-checkout', false);
        $this->assertTrue($details->getValue());
        $this->assertSame('enabled', $details->getVariant());
        $this->assertSame(['primary' => '#fff'], $client->getObjectValue('theme', []));
        $this->assertSame(
            ErrorCode::TARGETING_KEY_MISSING()->getValue(),
            $client->getStringDetails('needs-key', 'x')->getError()?->getResolutionErrorCode()->getValue(),
        );
        $this->assertSame(ErrorCode::FLAG_NOT_FOUND()->getValue(), $client->getStringDetails('missing', 'x')->getError()?->getResolutionErrorCode()->getValue());

        $this->assertCount(1, $this->history);
        $request = $this->history[0]['request'];
        $this->assertSame('https://flags.example.com/ofrep/v1/evaluate/flags', (string) $request->getUri());
        $this->assertSame(['context' => ['targetingKey' => 'user-123']], json_decode((string) $request->getBody(), true));
    }

    private function sdkClient(Response | ConnectException ...$responses): Client
    {
        return $this->sdkClientWith(false, ...$responses);
    }

    private function sdkClientWith(bool $bulk, Response | ConnectException ...$responses): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        $api = OpenFeatureAPI::getInstance();
        $api->setProvider(new OfrepProvider(new OfrepConfig(
            'https://flags.example.com/',
            headers: ['X-Request-Source' => 'integration'],
            bearerToken: 'secret',
            apiKey: 'api-key',
            httpClient: new GuzzleClient(['handler' => $stack]),
            bulkEvaluation: $bulk,
        )));

        return $api->getClient('ofrep-integration', '1.0');
    }
}
