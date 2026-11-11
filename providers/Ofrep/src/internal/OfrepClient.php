<?php

declare(strict_types=1);

namespace OpenFeature\Providers\Ofrep\internal;

use Closure;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\HttpFactory;
use JsonException;
use OpenFeature\Providers\Ofrep\OfrepConfig;
use OpenFeature\Providers\Ofrep\exception\OfrepException;
use OpenFeature\Providers\Ofrep\exception\RateLimitedException;
use OpenFeature\interfaces\flags\EvaluationContext;
use OpenFeature\interfaces\provider\ErrorCode;
use OpenFeature\interfaces\provider\Reason;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Throwable;

use function array_is_list;
use function array_key_exists;
use function ctype_digit;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function json_decode;
use function rawurlencode;
use function sprintf;
use function strtotime;
use function time;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * Sends single-flag OFREP evaluation requests and maps the responses.
 *
 * Holds the rate-limit state for one provider instance: after a 429 with a
 * `Retry-After` header, no request is sent until that time has passed.
 *
 * Internal to this package: not part of the public API and may change without notice.
 */
final class OfrepClient
{
    private const EVALUATE_PATH = '/ofrep/v1/evaluate/flags/';

    private readonly ClientInterface $httpClient;
    private readonly RequestFactoryInterface $requestFactory;
    private readonly StreamFactoryInterface $streamFactory;

    /** @var Closure(): int */
    private readonly Closure $clock;

    /** Unix timestamp before which no request is sent. */
    private ?int $retryAfter = null;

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

        $this->checkRateLimit();

        $request = $this->buildRequest($flagKey, $context);

        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface $e) {
            throw new OfrepException(ErrorCode::GENERAL(), 'OFREP request failed: ' . $e->getMessage(), [], $e);
        }

        return $this->handleResponse($flagKey, $response);
    }

    /**
     * @throws RateLimitedException
     */
    private function checkRateLimit(): void
    {
        if ($this->retryAfter === null) {
            return;
        }

        if (($this->clock)() < $this->retryAfter) {
            throw new RateLimitedException($this->retryAfter);
        }

        $this->retryAfter = null;
    }

    /**
     * @throws OfrepException
     */
    private function buildRequest(string $flagKey, ?EvaluationContext $context): RequestInterface
    {
        try {
            $body = ContextSerializer::toRequestBody($context);
        } catch (JsonException $e) {
            throw new OfrepException(ErrorCode::INVALID_CONTEXT(), 'Evaluation context cannot be encoded as JSON: ' . $e->getMessage(), [], $e);
        }

        $url = $this->config->getBaseUrl() . self::EVALUATE_PATH . rawurlencode($flagKey);

        $request = $this->requestFactory->createRequest('POST', $url)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json')
            ->withBody($this->streamFactory->createStream($body));

        // withHeader() replaces case-insensitively, so later sources override earlier ones.
        foreach ($this->config->getHeaders() as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        foreach ($this->resolveDynamicHeaders() as $name => $value) {
            $request = $request->withHeader($name, $value);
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
     * @throws OfrepException
     */
    private function handleResponse(string $flagKey, ResponseInterface $response): EvaluationSuccess
    {
        $status = $response->getStatusCode();

        switch ($status) {
            case 200:
                return $this->parseSuccess($flagKey, (string) $response->getBody());
            case 400:
                throw $this->evaluationFailure($response, ErrorCode::GENERAL(), 'Flag evaluation failed (HTTP 400)');
            case 401:
            case 403:
                throw new OfrepException(ErrorCode::GENERAL(), sprintf('Unauthorized by the OFREP service (HTTP %d)', $status));
            case 404:
                throw $this->evaluationFailure($response, ErrorCode::FLAG_NOT_FOUND(), sprintf('Flag "%s" not found', $flagKey));
            case 429:
                $this->retryAfter = $this->parseRetryAfter($response->getHeaderLine('Retry-After'));

                throw new RateLimitedException($this->retryAfter);
            default:
                /** @var mixed $details */
                $details = $this->decodeObject((string) $response->getBody())['errorDetails'] ?? null;
                $message = sprintf('Unexpected response from the OFREP service (HTTP %d)', $status);
                if (is_string($details) && $details !== '') {
                    $message .= ': ' . $details;
                }

                throw new OfrepException(ErrorCode::GENERAL(), $message);
        }
    }

    /**
     * @throws OfrepException
     */
    private function parseSuccess(string $flagKey, string $body): EvaluationSuccess
    {
        $data = $this->decodeObject($body);
        if ($data === null) {
            throw new OfrepException(ErrorCode::PARSE_ERROR(), sprintf('Invalid OFREP response for flag "%s": expected a JSON object', $flagKey));
        }

        // Not defined by the spec for single-flag 200 responses, but some services send it.
        if (isset($data['errorCode'])) {
            throw $this->failureFromData($data, ErrorCode::GENERAL(), sprintf('Flag "%s" evaluation failed', $flagKey));
        }

        $reason = $data['reason'] ?? Reason::UNKNOWN;
        if (!is_string($reason)) {
            throw new OfrepException(ErrorCode::PARSE_ERROR(), sprintf('Invalid OFREP response for flag "%s": reason must be a string', $flagKey));
        }

        $variant = $data['variant'] ?? null;
        if ($variant !== null && !is_string($variant)) {
            throw new OfrepException(ErrorCode::PARSE_ERROR(), sprintf('Invalid OFREP response for flag "%s": variant must be a string', $flagKey));
        }

        $metadata = $data['metadata'] ?? null;
        if ($metadata !== null && !is_array($metadata)) {
            throw new OfrepException(ErrorCode::PARSE_ERROR(), sprintf('Invalid OFREP response for flag "%s": metadata must be an object', $flagKey));
        }

        return new EvaluationSuccess(
            hasValue: array_key_exists('value', $data),
            value: $data['value'] ?? null,
            reason: $reason,
            variant: $variant,
            metadata: self::filterMetadata($metadata),
        );
    }

    private function evaluationFailure(ResponseInterface $response, ErrorCode $fallbackCode, string $fallbackMessage): OfrepException
    {
        $data = $this->decodeObject((string) $response->getBody());

        return $this->failureFromData($data ?? [], $fallbackCode, $fallbackMessage);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function failureFromData(array $data, ErrorCode $fallbackCode, string $fallbackMessage): OfrepException
    {
        $code = isset($data['errorCode']) && is_string($data['errorCode'])
            ? self::mapErrorCode($data['errorCode'])
            : $fallbackCode;

        /** @var mixed $details */
        $details = $data['errorDetails'] ?? null;
        $message = is_string($details) && $details !== '' ? $details : $fallbackMessage;

        /** @var mixed $metadata */
        $metadata = $data['metadata'] ?? null;

        return new OfrepException($code, $message, self::filterMetadata(is_array($metadata) ? $metadata : null));
    }

    /**
     * @return array<array-key, mixed>|null The decoded JSON object, or null if the body is not one.
     */
    private function decodeObject(string $body): ?array
    {
        if (trim($body) === '') {
            return null;
        }

        try {
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            return null;
        }

        return $data;
    }

    /**
     * Parses a `Retry-After` value given either as delay-seconds or as an HTTP-date.
     *
     * @return int|null Unix timestamp, or null when the header is absent or unparseable (no back-off is applied).
     */
    private function parseRetryAfter(string $header): ?int
    {
        $header = trim($header);
        if ($header === '') {
            return null;
        }

        if (ctype_digit($header)) {
            return ($this->clock)() + (int) $header;
        }

        $timestamp = strtotime($header);

        return $timestamp === false ? null : $timestamp;
    }

    private static function mapErrorCode(string $errorCode): ErrorCode
    {
        return match ($errorCode) {
            'PROVIDER_NOT_READY' => ErrorCode::PROVIDER_NOT_READY(),
            'FLAG_NOT_FOUND' => ErrorCode::FLAG_NOT_FOUND(),
            'PARSE_ERROR' => ErrorCode::PARSE_ERROR(),
            'TYPE_MISMATCH' => ErrorCode::TYPE_MISMATCH(),
            'TARGETING_KEY_MISSING' => ErrorCode::TARGETING_KEY_MISSING(),
            'INVALID_CONTEXT' => ErrorCode::INVALID_CONTEXT(),
            default => ErrorCode::GENERAL(),
        };
    }

    /**
     * Keeps only the entries the spec allows: string keys with boolean, string or number values.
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
