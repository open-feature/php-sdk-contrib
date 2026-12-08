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
use function is_finite;
use function is_string;
use function parse_url;
use function rtrim;
use function str_contains;
use function strtolower;

use const FILTER_VALIDATE_URL;
use const PHP_URL_SCHEME;

/**
 * Configuration for the {@see OfrepProvider}.
 */
class OfrepConfig
{
    public const DEFAULT_TIMEOUT = 10.0;
    public const DEFAULT_NETWORK_ERROR_BACKOFF = 5;

    private readonly string $baseUrl;

    /** @var array<string, string> */
    private readonly array $headers;

    /** @phpstan-var (Closure(): array<string, string>)|null */
    private readonly ?Closure $headersFactory;

    /**
     * @param string $baseUrl Base URL of the OFREP service, without `/ofrep`, e.g. `https://flags.example.com`.
     * @param array<string, string> $headers Headers sent with every request.
     * @param callable|null $headersFactory Called before each request. Its headers override `$headers`. Use it for rotating tokens.
     * @param float $timeout Request and connect timeout in seconds. Only used by the default Guzzle client.
     * @param string|null $bearerToken Sent as `Authorization: Bearer <token>`.
     * @param string|null $apiKey Sent as `X-API-Key: <key>`.
     * @param ClientInterface|null $httpClient PSR-18 client. Defaults to Guzzle.
     * @param RequestFactoryInterface|null $requestFactory PSR-17 request factory. Defaults to Guzzle's.
     * @param StreamFactoryInterface|null $streamFactory PSR-17 stream factory. Defaults to Guzzle's.
     * @param int $networkErrorBackoff Seconds to skip requests after a network failure. 0 disables it.
     * @param bool $bulkEvaluation Fetch all flags for a context in one request and cache them. When false, each
     *     evaluation is a single-flag request.
     * @param int $cacheTtl Seconds before a cached bulk evaluation is fetched again. 0 means never.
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
        private readonly int $networkErrorBackoff = self::DEFAULT_NETWORK_ERROR_BACKOFF,
        private readonly bool $bulkEvaluation = true,
        private readonly int $cacheTtl = 0,
    ) {
        $this->baseUrl = self::validateBaseUrl($baseUrl);

        if (!is_finite($timeout) || $timeout <= 0) {
            throw new InvalidConfigException('Timeout must be a finite number of seconds greater than 0');
        }

        if ($networkErrorBackoff < 0) {
            throw new InvalidConfigException('Network error backoff must not be negative');
        }

        if ($cacheTtl < 0) {
            throw new InvalidConfigException('Cache TTL must not be negative');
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

    public function getNetworkErrorBackoff(): int
    {
        return $this->networkErrorBackoff;
    }

    public function isBulkEvaluation(): bool
    {
        return $this->bulkEvaluation;
    }

    public function getCacheTtl(): int
    {
        return $this->cacheTtl;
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

        // A query or fragment would end up in front of the /ofrep path.
        if (str_contains($baseUrl, '?') || str_contains($baseUrl, '#')) {
            throw new InvalidConfigException('OFREP base URL must not contain a query string or fragment: ' . $baseUrl);
        }

        return rtrim($baseUrl, '/');
    }
}
