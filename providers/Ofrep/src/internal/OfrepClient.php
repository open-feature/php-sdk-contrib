<?php

declare(strict_types=1);

namespace OpenFeature\Providers\Ofrep\internal;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\HttpFactory;
use JsonException;
use OpenFeature\Providers\Ofrep\OfrepConfig;
use OpenFeature\Providers\Ofrep\exception\OfrepException;
use OpenFeature\Providers\Ofrep\exception\RateLimitedException;
use OpenFeature\interfaces\flags\EvaluationContext;
use OpenFeature\interfaces\provider\ErrorCode;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Throwable;

use function array_filter;
use function array_is_list;
use function array_key_exists;
use function ceil;
use function ctype_digit;
use function gmdate;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function json_decode;
use function rawurlencode;
use function sprintf;
use function time;
use function trim;

use const DATE_RFC3339;
use const JSON_THROW_ON_ERROR;
use const PHP_INT_MAX;

/**
 * Sends OFREP requests and maps the responses. Holds the bulk cache and back-off state for one provider.
 *
 * Not part of the public API.
 */
final class OfrepClient
{
    private const BULK_PATH = '/ofrep/v1/evaluate/flags';
    private const FLAG_PATH = '/ofrep/v1/evaluate/flags/';

    /** RFC 3339 with and without fractional seconds, and HTTP-date. */
    private const RETRY_AFTER_DATE_FORMATS = ['!' . DATE_RFC3339, '!Y-m-d\TH:i:s.uP', '!D, d M Y H:i:s \G\M\T'];

    private readonly ClientInterface $httpClient;
    private readonly RequestFactoryInterface $requestFactory;
    private readonly StreamFactoryInterface $streamFactory;

    /** @var Closure(): int */
    private readonly Closure $clock;

    /** Unix time before which no request is sent, set by a 429. */
    private ?int $retryAfter = null;

    /** Unix time before which no request is sent, set by a network failure. */
    private ?int $networkBackoffUntil = null;

    /**
     * Bulk evaluations keyed by request body, so one entry per context.
     *
     * @var array<string, array{fetchedAt: int, etag: string, flags: array<string, array<array-key, mixed>>, failure: OfrepException|null}>
     */
    private array $bulkCache = [];

    /**
     * @param (Closure(): int)|null $clock Returns the current Unix time. Defaults to {@see time()}.
     */
    public function __construct(private readonly OfrepConfig $config, ?Closure $clock = null)
    {
        $this->httpClient = $config->getHttpClient() ?? new GuzzleClient([
            'timeout' => $config->getTimeout(),
            'connect_timeout' => $config->getTimeout(),
        ]);
        $defaultFactory = new HttpFactory();
        $this->requestFactory = $config->getRequestFactory() ?? $defaultFactory;
        $this->streamFactory = $config->getStreamFactory() ?? $defaultFactory;
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * @throws OfrepException
     */
    public function evaluate(string $flagKey, ?EvaluationContext $context): EvaluationSuccess
    {
        if ($flagKey === '') {
            throw new OfrepException(ErrorCode::FLAG_NOT_FOUND(), 'Flag key must not be empty');
        }

        $body = self::requestBody($context);

        if (!$this->config->isBulkEvaluation()) {
            return $this->handleResponse($flagKey, $this->send(self::FLAG_PATH . rawurlencode($flagKey), $body));
        }

        $flags = $this->bulkEvaluation($body);
        if (!isset($flags[$flagKey])) {
            throw new OfrepException(ErrorCode::FLAG_NOT_FOUND(), sprintf('Flag "%s" not found', $flagKey));
        }

        return $this->parseEvaluation($flagKey, $flags[$flagKey]);
    }

    /**
     * Clears cached bulk evaluations.
     */
    public function clearCache(): void
    {
        $this->bulkCache = [];
    }

    /**
     * @return array<string, array<array-key, mixed>> Flag evaluations by key.
     *
     * @throws OfrepException
     */
    private function bulkEvaluation(string $body): array
    {
        $now = ($this->clock)();
        $ttl = $this->config->getCacheTtl();
        $cached = $this->bulkCache[$body] ?? null;

        if ($cached !== null && ($ttl === 0 || $now < $cached['fetchedAt'] + $ttl)) {
            if ($cached['failure'] !== null) {
                throw $cached['failure'];
            }

            return $cached['flags'];
        }

        $etag = $cached['etag'] ?? '';
        $response = $this->send(self::BULK_PATH, $body, $etag === '' ? [] : ['If-None-Match' => $etag]);

        if ($ttl > 0) {
            // Prune so expired entries don't build up in long-running workers.
            $this->bulkCache = array_filter($this->bulkCache, static fn (array $entry): bool => $now < $entry['fetchedAt'] + $ttl);
        }

        if ($cached !== null && $etag !== '' && $response->getStatusCode() === 304) {
            $flags = $cached['flags'];
        } else {
            try {
                $flags = $this->handleBulkResponse($response);
            } catch (RateLimitedException $e) {
                // Not cached: Retry-After decides when to try again.
                throw $e;
            } catch (OfrepException $e) {
                // Cache the failure so the context isn't retried on every evaluation.
                $this->bulkCache[$body] = ['fetchedAt' => $now, 'etag' => '', 'flags' => [], 'failure' => $e];

                throw $e;
            }
            $etag = $response->getHeaderLine('ETag');
        }

        $this->bulkCache[$body] = ['fetchedAt' => $now, 'etag' => $etag, 'flags' => $flags, 'failure' => null];

        return $flags;
    }

    /**
     * @throws OfrepException
     */
    private static function requestBody(?EvaluationContext $context): string
    {
        try {
            return ContextSerializer::toRequestBody($context);
        } catch (JsonException $e) {
            throw new OfrepException(ErrorCode::INVALID_CONTEXT(), 'Evaluation context cannot be encoded as JSON: ' . $e->getMessage(), [], $e);
        }
    }

    /**
     * @param array<string, string> $extraHeaders
     *
     * @throws OfrepException
     */
    private function send(string $path, string $body, array $extraHeaders = []): ResponseInterface
    {
        $this->checkBackoff();

        $request = $this->buildRequest($path, $body, $extraHeaders);

        try {
            return $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface $e) {
            // Back off so a service that is down doesn't cost a timeout per evaluation.
            if ($e instanceof NetworkExceptionInterface && $this->config->getNetworkErrorBackoff() > 0) {
                $this->networkBackoffUntil = ($this->clock)() + $this->config->getNetworkErrorBackoff();
            }

            throw new OfrepException(ErrorCode::GENERAL(), 'OFREP request failed: ' . $e->getMessage(), [], $e);
        }
    }

    /**
     * @throws OfrepException
     */
    private function checkBackoff(): void
    {
        $now = ($this->clock)();

        if ($this->retryAfter !== null && $now < $this->retryAfter) {
            throw new RateLimitedException($this->retryAfter);
        }
        $this->retryAfter = null;

        if ($this->networkBackoffUntil !== null && $now < $this->networkBackoffUntil) {
            throw new OfrepException(ErrorCode::GENERAL(), sprintf(
                'Not calling the OFREP service until %s after a network failure',
                gmdate(DATE_RFC3339, $this->networkBackoffUntil),
            ));
        }
        $this->networkBackoffUntil = null;
    }

    /**
     * @param array<string, string> $extraHeaders
     *
     * @throws OfrepException
     */
    private function buildRequest(string $path, string $body, array $extraHeaders): RequestInterface
    {
        $request = $this->requestFactory->createRequest('POST', $this->config->getBaseUrl() . $path)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json')
            ->withBody($this->streamFactory->createStream($body));

        // Apply each source in turn so later ones win: withHeader() replaces case-insensitively. Merging the arrays first
        // would not work, because a replaced key keeps its position and can land before a case variant it should replace.
        foreach ([$this->config->getHeaders(), $this->resolveDynamicHeaders(), $extraHeaders] as $headers) {
            foreach ($headers as $name => $value) {
                $request = $request->withHeader($name, $value);
            }
        }

        return $request;
    }

    /**
     * @return array<string, string>
     *
     * @throws OfrepException
     */
    private function resolveDynamicHeaders(): array
    {
        $factory = $this->config->getHeadersFactory();
        if ($factory === null) {
            return [];
        }

        try {
            /** @var mixed $headers */
            $headers = $factory();
        } catch (Throwable $e) {
            throw new OfrepException(ErrorCode::GENERAL(), 'Headers factory failed: ' . $e->getMessage(), [], $e);
        }

        if (!is_array($headers)) {
            throw new OfrepException(ErrorCode::GENERAL(), 'Headers factory must return an array of string headers');
        }

        $valid = [];
        foreach ($headers as $name => $value) {
            if (!is_string($name) || $name === '' || !is_string($value)) {
                throw new OfrepException(ErrorCode::GENERAL(), 'Headers factory must return an array of string headers');
            }
            $valid[$name] = $value;
        }

        return $valid;
    }

    /**
     * Maps a single-flag response.
     *
     * @throws OfrepException
     */
    private function handleResponse(string $flagKey, ResponseInterface $response): EvaluationSuccess
    {
        return match ($response->getStatusCode()) {
            200 => $this->parseEvaluation($flagKey, self::decodeObject((string) $response->getBody()) ?? throw self::parseError($flagKey, 'expected a JSON object')),
            400 => throw self::failure(self::bodyFields($response), null, 'Flag evaluation failed (HTTP 400)'),
            // Always FLAG_NOT_FOUND, whatever the body says.
            404 => throw self::failure(self::bodyFields($response), ErrorCode::FLAG_NOT_FOUND(), sprintf('Flag "%s" not found', $flagKey)),
            default => throw $this->otherFailure($response),
        };
    }

    /**
     * Maps a bulk response.
     *
     * @return array<string, array<array-key, mixed>> The flag evaluations by flag key.
     *
     * @throws OfrepException
     */
    private function handleBulkResponse(ResponseInterface $response): array
    {
        return match ($response->getStatusCode()) {
            200 => self::parseBulkSuccess((string) $response->getBody()),
            400 => throw self::failure(self::bodyFields($response), null, 'Bulk flag evaluation failed (HTTP 400)'),
            404 => throw new OfrepException(ErrorCode::GENERAL(), 'The OFREP service has no bulk evaluation endpoint (HTTP 404); set bulkEvaluation to false'),
            default => throw $this->otherFailure($response),
        };
    }

    /**
     * Handles statuses that mean the same for single-flag and bulk requests.
     */
    private function otherFailure(ResponseInterface $response): OfrepException
    {
        $status = $response->getStatusCode();

        if ($status === 401 || $status === 403) {
            return new OfrepException(ErrorCode::GENERAL(), sprintf('Unauthorized by the OFREP service (HTTP %d)', $status));
        }

        if ($status === 429) {
            $this->retryAfter = $this->parseRetryAfter($response->getHeaderLine('Retry-After'));

            return new RateLimitedException($this->retryAfter);
        }

        /** @var mixed $details */
        $details = self::bodyFields($response)['errorDetails'] ?? null;
        $message = sprintf('Unexpected response from the OFREP service (HTTP %d)', $status);
        if (is_string($details) && $details !== '') {
            $message .= ': ' . $details;
        }

        return new OfrepException(ErrorCode::GENERAL(), $message);
    }

    /**
     * Indexes bulk response items by flag key. Items are validated when their flag is evaluated, so a bad item
     * only affects its own flag. Items without a string key are skipped.
     *
     * @return array<string, array<array-key, mixed>>
     *
     * @throws OfrepException
     */
    private static function parseBulkSuccess(string $body): array
    {
        $flags = self::decodeObject($body)['flags'] ?? null;
        if (!is_array($flags) || !array_is_list($flags)) {
            throw new OfrepException(ErrorCode::PARSE_ERROR(), 'Invalid OFREP bulk response: flags is required and must be an array');
        }

        $byKey = [];
        /** @var mixed $flag */
        foreach ($flags as $flag) {
            if (self::isJsonObject($flag) && isset($flag['key']) && is_string($flag['key'])) {
                $byKey[$flag['key']] = $flag;
            }
        }

        return $byKey;
    }

    /**
     * Maps a single-flag response body or a bulk response item.
     *
     * @param array<array-key, mixed> $fields
     *
     * @throws OfrepException
     */
    private function parseEvaluation(string $flagKey, array $fields): EvaluationSuccess
    {
        // Bulk failure items have an errorCode. A single-flag 200 shouldn't, but treat it as an error if it does.
        if (isset($fields['errorCode'])) {
            throw self::failure($fields, null, sprintf('Flag "%s" evaluation failed', $flagKey));
        }

        if (!isset($fields['key']) || !is_string($fields['key'])) {
            throw self::parseError($flagKey, 'key is required and must be a string');
        }

        // Bulk items are looked up by key, so only a single-flag response can be for another flag.
        if ($fields['key'] !== $flagKey) {
            throw self::parseError($flagKey, sprintf('response is for flag "%s"', $fields['key']));
        }

        $reason = $fields['reason'] ?? null;
        if (!is_string($reason)) {
            throw self::parseError($flagKey, 'reason is required and must be a string');
        }

        $variant = $fields['variant'] ?? null;
        if ($variant !== null && !is_string($variant)) {
            throw self::parseError($flagKey, 'variant must be a string');
        }

        $metadata = $fields['metadata'] ?? null;
        if ($metadata !== null && !self::isJsonObject($metadata)) {
            throw self::parseError($flagKey, 'metadata must be an object');
        }

        return new EvaluationSuccess(
            hasValue: array_key_exists('value', $fields),
            value: $fields['value'] ?? null,
            reason: $reason,
            variant: $variant,
            metadata: self::filterMetadata($metadata),
        );
    }

    private static function parseError(string $flagKey, string $problem): OfrepException
    {
        return new OfrepException(ErrorCode::PARSE_ERROR(), sprintf('Invalid OFREP response for flag "%s": %s', $flagKey, $problem));
    }

    /**
     * @return array<array-key, mixed> The fields of the JSON object body, or an empty array if the body is not one.
     */
    private static function bodyFields(ResponseInterface $response): array
    {
        return self::decodeObject((string) $response->getBody()) ?? [];
    }

    /**
     * @return array<array-key, mixed>|null The decoded JSON object, or null if the body is not one.
     */
    private static function decodeObject(string $body): ?array
    {
        try {
            /** @var mixed $data */
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return self::isJsonObject($data) ? $data : null;
    }

    /**
     * Whether a decoded value was a JSON object. `[]` and `{}` decode the same, so both count.
     *
     * @phpstan-assert-if-true array<array-key, mixed> $value
     */
    public static function isJsonObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }

    /**
     * Builds the exception for an error response body.
     *
     * @param array<array-key, mixed> $fields
     * @param ErrorCode|null $code Error code to use, or null to read it from the body.
     */
    private static function failure(array $fields, ?ErrorCode $code, string $fallbackMessage): OfrepException
    {
        if ($code === null) {
            /** @var mixed $errorCode */
            $errorCode = $fields['errorCode'] ?? null;
            // isValid() is strict, so non-string codes fall back to GENERAL.
            $code = ErrorCode::isValid($errorCode) ? ErrorCode::from($errorCode) : ErrorCode::GENERAL();
        }

        /** @var mixed $details */
        $details = $fields['errorDetails'] ?? null;
        $message = is_string($details) && $details !== '' ? $details : $fallbackMessage;

        /** @var mixed $metadata */
        $metadata = $fields['metadata'] ?? null;

        return new OfrepException($code, $message, self::filterMetadata(self::isJsonObject($metadata) ? $metadata : null));
    }

    /**
     * Parses `Retry-After` given as seconds, an RFC 3339 date or an HTTP-date.
     *
     * @return int|null Unix time, or null if the header is missing or invalid.
     */
    private function parseRetryAfter(string $header): ?int
    {
        $header = trim($header);
        if ($header === '') {
            return null;
        }

        if (ctype_digit($header)) {
            $now = ($this->clock)();
            // Clamp so huge values don't overflow to float.
            $seconds = (int) $header;

            return $seconds > PHP_INT_MAX - $now ? PHP_INT_MAX : $now + $seconds;
        }

        foreach (self::RETRY_AFTER_DATE_FORMATS as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $header, new DateTimeZone('UTC'));
            // getLastErrors() returns an array when an invalid date such as 30 Feb was rolled over.
            if ($date !== false && !is_array(DateTimeImmutable::getLastErrors())) {
                // Round fractional seconds up.
                return (int) ceil((float) $date->format('U.u'));
            }
        }

        return null;
    }

    /**
     * Keeps string keys with bool, string or number values, as the spec allows.
     *
     * @param array<array-key, mixed>|null $metadata
     *
     * @return array<string, bool|string|int|float>
     */
    private static function filterMetadata(?array $metadata): array
    {
        $filtered = [];
        /** @var mixed $value */
        foreach ($metadata ?? [] as $key => $value) {
            if (is_string($key) && (is_bool($value) || is_string($value) || is_int($value) || is_float($value))) {
                $filtered[$key] = $value;
            }
        }

        return $filtered;
    }
}
