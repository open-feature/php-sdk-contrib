<?php

declare(strict_types=1);

namespace OpenFeature\Providers\Ofrep\Test\unit;

use Closure;
use OpenFeature\Providers\Ofrep\OfrepConfig;
use OpenFeature\Providers\Ofrep\exception\InvalidConfigException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OfrepConfigTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function invalidBaseUrls(): array
    {
        return [
            'empty' => [''],
            'not a url' => ['not a url'],
            'missing scheme' => ['flags.example.com'],
            'ftp scheme' => ['ftp://flags.example.com'],
            'file scheme' => ['file:///etc/passwd'],
        ];
    }

    #[DataProvider('invalidBaseUrls')]
    public function testRejectsInvalidBaseUrl(string $baseUrl): void
    {
        $this->expectException(InvalidConfigException::class);

        new OfrepConfig($baseUrl);
    }

    public function testStripsTrailingSlashFromBaseUrl(): void
    {
        $this->assertSame('https://flags.example.com/api', (new OfrepConfig('https://flags.example.com/api/'))->getBaseUrl());
        $this->assertSame('http://localhost:8016', (new OfrepConfig('http://localhost:8016'))->getBaseUrl());
    }

    public function testDefaults(): void
    {
        $config = new OfrepConfig('https://flags.example.com');

        $this->assertSame(10.0, $config->getTimeout());
        $this->assertSame([], $config->getHeaders());
        $this->assertNull($config->getHeadersFactory());
        $this->assertNull($config->getHttpClient());
        $this->assertNull($config->getRequestFactory());
        $this->assertNull($config->getStreamFactory());
    }

    public function testRejectsNonPositiveTimeout(): void
    {
        $this->expectException(InvalidConfigException::class);

        new OfrepConfig('https://flags.example.com', timeout: 0.0);
    }

    public function testBearerTokenAndApiKeyBecomeHeaders(): void
    {
        $config = new OfrepConfig(
            'https://flags.example.com',
            headers: ['X-Custom' => 'yes'],
            bearerToken: 'secret-token',
            apiKey: 'secret-key',
        );

        $this->assertSame(
            [
                'X-Custom' => 'yes',
                'Authorization' => 'Bearer secret-token',
                'X-API-Key' => 'secret-key',
            ],
            $config->getHeaders(),
        );
    }

    public function testEmptyCredentialsAreIgnored(): void
    {
        $config = new OfrepConfig('https://flags.example.com', bearerToken: '', apiKey: '');

        $this->assertSame([], $config->getHeaders());
    }

    public function testHeadersFactoryIsStoredAsClosure(): void
    {
        $config = new OfrepConfig('https://flags.example.com', headersFactory: [self::class, 'headers']);

        $factory = $config->getHeadersFactory();
        $this->assertInstanceOf(Closure::class, $factory);
        $this->assertSame(['X-Dynamic' => '1'], $factory());
    }

    /**
     * @return array<string, string>
     */
    public static function headers(): array
    {
        return ['X-Dynamic' => '1'];
    }
}
