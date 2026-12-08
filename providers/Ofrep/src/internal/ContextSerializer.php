<?php

declare(strict_types=1);

namespace OpenFeature\Providers\Ofrep\internal;

use DateTimeInterface;
use JsonException;
use OpenFeature\Providers\Ofrep\exception\OfrepException;
use OpenFeature\interfaces\flags\EvaluationContext;
use OpenFeature\interfaces\provider\ErrorCode;

use function array_key_exists;
use function is_array;
use function is_string;
use function json_encode;

use const DATE_RFC3339_EXTENDED;
use const JSON_ERROR_DEPTH;
use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Builds the JSON body of an OFREP evaluation request.
 *
 * Not part of the public API.
 */
final class ContextSerializer
{
    /** The same as json_encode()'s default. Also stops normalize() from looping on a self-referencing array. */
    private const MAX_DEPTH = 512;

    /**
     * @return string `{"context": {...}}`
     *
     * @throws JsonException for values JSON can't encode, such as NAN, invalid UTF-8 or nesting deeper than 512 levels.
     * @throws OfrepException if a `targetingKey` attribute stands in for the targeting key but is not a string.
     */
    public static function toRequestBody(?EvaluationContext $context): string
    {
        $fields = [];

        if ($context !== null) {
            /** @var array<string, mixed> $fields */
            $fields = self::normalize($context->getAttributes()->toArray());

            $targetingKey = $context->getTargetingKey();
            if ($targetingKey !== null) {
                $fields['targetingKey'] = $targetingKey;
            } elseif (array_key_exists('targetingKey', $fields) && !is_string($fields['targetingKey'])) {
                // OFREP requires the targeting key to be a string.
                throw new OfrepException(ErrorCode::INVALID_CONTEXT(), 'The targetingKey attribute must be a string');
            }
        }

        // Cast to object so an empty context encodes as `{}`, not `[]`.
        return json_encode(
            ['context' => (object) $fields],
            JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * Converts DateTime values at any depth to RFC 3339 strings.
     *
     * @param array<array-key, mixed> $values
     *
     * @return array<array-key, mixed>
     *
     * @throws JsonException if the values are nested deeper than {@see self::MAX_DEPTH}.
     */
    private static function normalize(array $values, int $depth = 1): array
    {
        if ($depth > self::MAX_DEPTH) {
            throw new JsonException('Maximum stack depth exceeded', JSON_ERROR_DEPTH);
        }

        /** @var mixed $value */
        foreach ($values as $key => $value) {
            if ($value instanceof DateTimeInterface) {
                $values[$key] = $value->format(DATE_RFC3339_EXTENDED);
            } elseif (is_array($value)) {
                $values[$key] = self::normalize($value, $depth + 1);
            }
        }

        return $values;
    }
}
