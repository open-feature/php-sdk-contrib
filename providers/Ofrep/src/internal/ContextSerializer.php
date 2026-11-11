<?php

declare(strict_types=1);

namespace OpenFeature\Providers\Ofrep\internal;

use DateTimeInterface;
use JsonException;
use OpenFeature\interfaces\flags\EvaluationContext;

use function is_array;
use function json_encode;

use const DATE_RFC3339_EXTENDED;
use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Builds the JSON body of an OFREP evaluation request.
 *
 * Internal to this package: not part of the public API and may change without notice.
 */
final class ContextSerializer
{
    /**
     * @return string `{"context": {...}}`
     *
     * @throws JsonException if the context holds a value JSON cannot represent (e.g. NAN or invalid UTF-8).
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
            }
        }

        // Cast to object so an empty context encodes as `{}`, not `[]`.
        return json_encode(
            ['context' => (object) $fields],
            JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * Converts DateTime values (at any depth) to RFC 3339 strings, which json_encode
     * would otherwise turn into `{"date": ..., "timezone_type": ...}` objects.
     *
     * @param array<array-key, mixed> $values
     *
     * @return array<array-key, mixed>
     */
    private static function normalize(array $values): array
    {
        /** @var mixed $value */
        foreach ($values as $key => $value) {
            if ($value instanceof DateTimeInterface) {
                $values[$key] = $value->format(DATE_RFC3339_EXTENDED);
            } elseif (is_array($value)) {
                $values[$key] = self::normalize($value);
            }
        }

        return $values;
    }
}
