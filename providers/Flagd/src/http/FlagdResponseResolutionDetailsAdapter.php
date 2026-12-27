<?php

declare(strict_types=1);

namespace OpenFeature\Providers\Flagd\http;

use DateTime;
use OpenFeature\Providers\Flagd\common\ResponseCodeErrorCodeMap;
use OpenFeature\implementation\provider\ResolutionDetailsBuilder;
use OpenFeature\implementation\provider\ResolutionError;
use OpenFeature\interfaces\provider\ErrorCode;
use OpenFeature\interfaces\provider\ResolutionDetails;

class FlagdResponseResolutionDetailsAdapter
{
    /**
     * @param mixed[]|bool|DateTime|float|int|string|null $defaultValue
     */
    public static function forTypeMismatch(mixed $defaultValue): ResolutionDetails
    {
        return (new ResolutionDetailsBuilder())
            ->withValue($defaultValue)
            ->withError(new ResolutionError(ErrorCode::TYPE_MISMATCH()))
            ->build();
    }

    /**
     * @param string[] $response
     * @param mixed[]|bool|DateTime|float|int|string|null $defaultValue
     */
    public static function forError(array $response, mixed $defaultValue): ResolutionDetails
    {
        $responseCode = $response['code'];
        $responseErrorCode = $responseCode ? ResponseCodeErrorCodeMap::get($responseCode) : null;
        if ($responseErrorCode !== null) {
            $resolutionError = new ResolutionError(
                $responseErrorCode,
                $response['message'] ?? (string) ErrorCode::GENERAL(),
            );
        } else {
            $resolutionError = new ResolutionError(ErrorCode::GENERAL(), (string) ErrorCode::GENERAL());
        }

        return (new ResolutionDetailsBuilder())
            ->withValue($defaultValue)
            ->withError($resolutionError)
            ->build();
    }

    /**
     * The flag resolved successfully but carried no value, so the caller's default is returned.
     * The reason reported by flagd is preserved as-is, since this covers both a disabled flag
     * (`DISABLED`) and a flag with no default variant (`DEFAULT`).
     *
     * @param mixed[]|bool|DateTime|float|int|string|null $defaultValue
     * @param array<string, bool|float|int|string>|null $metadata
     */
    public static function forAbsentValue(mixed $defaultValue, ?string $reason, ?array $metadata = null): ResolutionDetails
    {
        $builder = (new ResolutionDetailsBuilder())->withValue($defaultValue);

        if ($metadata !== null) {
            $builder->withMetadata($metadata);
        }

        if ($reason !== null && $reason !== '') {
            $builder->withReason($reason);
        }

        return $builder->build();
    }

    /**
     * @param array{value: mixed[]|bool|DateTime|float|int|string|null, variant: ?string, reason: ?string, metadata?: array<string, bool|float|int|string>|null} $response
     */
    public static function forSuccess(array $response): ResolutionDetails
    {
        $builder = new ResolutionDetailsBuilder();

        $builder->withValue($response['value']);

        if (isset($response['variant'])) {
            $builder->withVariant($response['variant']);
        }

        if (isset($response['reason'])) {
            $builder->withReason($response['reason']);
        }

        if (isset($response['metadata'])) {
            $builder->withMetadata($response['metadata']);
        }

        return $builder->build();
    }
}
