<?php

declare(strict_types=1);

namespace OpenFeature\Providers\Ofrep;

use OpenFeature\Providers\Ofrep\exception\OfrepException;
use OpenFeature\Providers\Ofrep\internal\OfrepClient;
use OpenFeature\implementation\provider\AbstractProvider;
use OpenFeature\implementation\provider\ResolutionDetailsBuilder;
use OpenFeature\implementation\provider\ResolutionError;
use OpenFeature\interfaces\flags\EvaluationContext;
use OpenFeature\interfaces\flags\FlagValueType;
use OpenFeature\interfaces\provider\ErrorCode;
use OpenFeature\interfaces\provider\Provider;
use OpenFeature\interfaces\provider\Reason;
use OpenFeature\interfaces\provider\ResolutionDetails;
use Throwable;

use function floor;
use function get_debug_type;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function sprintf;
use function strtolower;

use const PHP_INT_MIN;

/**
 * OpenFeature provider for services that implement the OpenFeature Remote Evaluation Protocol (OFREP).
 *
 * @see https://github.com/open-feature/protocol
 */
class OfrepProvider extends AbstractProvider implements Provider
{
    protected static string $NAME = 'OpenFeature Remote Evaluation Protocol Provider';

    private readonly OfrepClient $client;

    public function __construct(OfrepConfig $config)
    {
        $this->client = new OfrepClient($config);
    }

    /**
     * Clears cached bulk evaluations. In long-running workers, call this at the start of each request.
     */
    public function clearCache(): void
    {
        $this->client->clearCache();
    }

    public function resolveBooleanValue(string $flagKey, bool $defaultValue, ?EvaluationContext $context = null): ResolutionDetails
    {
        return $this->evaluate($flagKey, $defaultValue, FlagValueType::BOOLEAN, $context);
    }

    public function resolveStringValue(string $flagKey, string $defaultValue, ?EvaluationContext $context = null): ResolutionDetails
    {
        return $this->evaluate($flagKey, $defaultValue, FlagValueType::STRING, $context);
    }

    public function resolveIntegerValue(string $flagKey, int $defaultValue, ?EvaluationContext $context = null): ResolutionDetails
    {
        return $this->evaluate($flagKey, $defaultValue, FlagValueType::INTEGER, $context);
    }

    public function resolveFloatValue(string $flagKey, float $defaultValue, ?EvaluationContext $context = null): ResolutionDetails
    {
        return $this->evaluate($flagKey, $defaultValue, FlagValueType::FLOAT, $context);
    }

    /**
     * @param mixed[] $defaultValue
     */
    public function resolveObjectValue(string $flagKey, array $defaultValue, ?EvaluationContext $context = null): ResolutionDetails
    {
        return $this->evaluate($flagKey, $defaultValue, FlagValueType::OBJECT, $context);
    }

    /**
     * @param bool|string|int|float|mixed[] $defaultValue
     * @param string $type One of the {@see FlagValueType} constants.
     *
     * @phpstan-param FlagValueType::* $type
     */
    private function evaluate(string $flagKey, bool | string | int | float | array $defaultValue, string $type, ?EvaluationContext $context): ResolutionDetails
    {
        try {
            $result = $this->client->evaluate($flagKey, $context);
        } catch (OfrepException $e) {
            return self::error($defaultValue, $e->getErrorCode(), $e->getMessage(), $e->getFlagMetadata());
        } catch (Throwable $e) {
            return self::error($defaultValue, ErrorCode::GENERAL(), 'An error occurred while evaluating the flag: ' . $e->getMessage());
        }

        if (!$result->hasValue) {
            // No value: use the caller's default.
            $builder = (new ResolutionDetailsBuilder())
                ->withValue($defaultValue)
                ->withReason($result->reason)
                ->withMetadata($result->metadata);
            if ($result->variant !== null) {
                $builder->withVariant($result->variant);
            }

            return $builder->build();
        }

        $value = self::coerce($result->value, $type);
        if ($value === null) {
            return self::error(
                $defaultValue,
                ErrorCode::TYPE_MISMATCH(),
                sprintf('Flag "%s" resolved to %s, expected %s', $flagKey, get_debug_type($result->value), strtolower($type)),
                $result->metadata,
            );
        }

        $builder = (new ResolutionDetailsBuilder())
            ->withValue($value)
            ->withReason($result->reason)
            ->withMetadata($result->metadata);
        if ($result->variant !== null) {
            $builder->withVariant($result->variant);
        }

        return $builder->build();
    }

    /**
     * Returns the value as the requested type, or null if it does not match.
     *
     * @param string $type One of the {@see FlagValueType} constants.
     *
     * @return bool|string|int|float|mixed[]|null
     *
     * @phpstan-param FlagValueType::* $type
     */
    private static function coerce(mixed $value, string $type): bool | string | int | float | array | null
    {
        return match ($type) {
            FlagValueType::BOOLEAN => is_bool($value) ? $value : null,
            FlagValueType::STRING => is_string($value) ? $value : null,
            FlagValueType::INTEGER => self::toInteger($value),
            // json_decode() returns whole numbers as int.
            FlagValueType::FLOAT => is_float($value) || is_int($value) ? (float) $value : null,
            FlagValueType::OBJECT => OfrepClient::isJsonObject($value) ? $value : null,
        };
    }

    /**
     * Accepts whole-number floats such as 3.0, as JSON Schema `integer` does.
     */
    private static function toInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        // The range check keeps the cast from overflowing.
        if (is_float($value) && floor($value) === $value && $value >= (float) PHP_INT_MIN && $value < -(float) PHP_INT_MIN) {
            return (int) $value;
        }

        return null;
    }

    /**
     * @param bool|string|int|float|mixed[] $defaultValue
     * @param array<string, bool|string|int|float> $metadata
     */
    private static function error(bool | string | int | float | array $defaultValue, ErrorCode $code, string $message, array $metadata = []): ResolutionDetails
    {
        $builder = (new ResolutionDetailsBuilder())
            ->withValue($defaultValue)
            ->withReason(Reason::ERROR)
            ->withError(new ResolutionError($code, $message));
        if ($metadata !== []) {
            $builder->withMetadata($metadata);
        }

        return $builder->build();
    }
}
