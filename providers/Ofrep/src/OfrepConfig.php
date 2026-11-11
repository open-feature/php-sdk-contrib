<?php

declare(strict_types=1);

namespace OpenFeature\Providers\Ofrep;

use Closure;
use OpenFeature\Providers\Ofrep\exception\InvalidConfigException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

use function filter_var;
use function in_array;
use function is_string;
use function parse_url;
use function rtrim;
use function strtolower;

use const FILTER_VALIDATE_URL;
use const PHP_URL_SCHEME;

/**
 * Configuration for the {@see OfrepProvider}.
 */
class OfrepConfig
{
    public const DEFAULT_TIMEOUT = 10.0;

    private readonly string $baseUrl;

    /** @var array<string, string> */
    private readonly array $headers;

    /** @phpstan-var (Closure(): array<string, string>)|null */
    private readonly ?Closure $headersFactory;

    /**
     * @param string $baseUrl Base URL of the OFREP service, without the `/ofrep` path, e.g. `https://flags.example.com`.
     * @param array<string, string> $headers Static headers sent with every request.
     * @param callable|null $headersFactory Called before every request; the headers it
     *     returns are applied after the static headers, overriding any with the same name. Use this for tokens that rotate.
     * @param float $timeout Request and connection timeout in seconds. It only applies to the default Guzzle client:
     *     when you pass your own `$httpClient`, configure its timeout yourself.
     * @param string|null $bearerToken Sent as `Authorization: Bearer <token>`.
     * @param string|null $apiKey Sent as `X-API-Key: <key>`.
     * @param ClientInterface|null $httpClient A PSR-18 client to use instead of the default Guzzle client.
     * @param RequestFactoryInterface|null $requestFactory A PSR-17 request factory. Defaults to Guzzle's.
     * @param StreamFactoryInterface|null $streamFactory A PSR-17 stream factory. Defaults to Guzzle's.
     *
     * @throws InvalidConfigException
     *
     * @phpstan-param (callable(): array<string, string>)|null $headersFactory
     */
    public function __construct(
        string $baseUrl,
        array $headers = [],
        ?callable $headersFactory = null,
        private readonly float $timeout = self::DEFAULT_TIMEOUT,
        ?string $bearerToken = null,
        ?string $apiKey = null,
        private readonly ?ClientInterface $httpClient = null,
        private readonly ?RequestFactoryInterface $requestFactory = null,
        private readonly ?StreamFactoryInterface $streamFactory = null,
    ) {
        $this->baseUrl = self::validateBaseUrl($baseUrl);

        if ($timeout <= 0) {
            throw new InvalidConfigException('Timeout must be greater than 0 seconds');
        }

        if ($bearerToken !== null && $bearerToken !== '') {
            $headers['Authorization'] = 'Bearer ' . $bearerToken;
        }
        if ($apiKey !== null && $apiKey !== '') {
            $headers['X-API-Key'] = $apiKey;
        }

        $this->headers = $headers;
        $this->headersFactory = $headersFactory === null ? null : Closure::fromCallable($headersFactory);
    }

    /**
     * The validated base URL, without a trailing slash.
     */
    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * @phpstan-return (Closure(): array<string, string>)|null
     */
    public function getHeadersFactory(): ?Closure
    {
        return $this->headersFactory;
    }

    public function getTimeout(): float
    {
        return $this->timeout;
    }

    public function getHttpClient(): ?ClientInterface
    {
        return $this->httpClient;
    }

    public function getRequestFactory(): ?RequestFactoryInterface
    {
        return $this->requestFactory;
    }

    public function getStreamFactory(): ?StreamFactoryInterface
    {
        return $this->streamFactory;
    }

    /**
     * @throws InvalidConfigException
     */
    private static function validateBaseUrl(string $baseUrl): string
    {
        if (filter_var($baseUrl, FILTER_VALIDATE_URL) === false) {
            throw new InvalidConfigException('Invalid OFREP base URL: ' . $baseUrl);
        }

        $scheme = parse_url($baseUrl, PHP_URL_SCHEME);
        if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true)) {
            throw new InvalidConfigException('OFREP base URL must use http or https: ' . $baseUrl);
        }

        return rtrim($baseUrl, '/');
    }
}
