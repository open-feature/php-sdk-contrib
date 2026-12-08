<?php

declare(strict_types=1);

namespace OpenFeature\Providers\Ofrep\internal;

/**
 * A successful flag evaluation.
 *
 * Not part of the public API.
 */
final class EvaluationSuccess
{
    /**
     * @param bool $hasValue False when the response had no `value`, meaning the caller's default applies.
     * @param array<string, bool|string|int|float> $metadata
     */
    public function __construct(
        public readonly bool $hasValue,
        public readonly mixed $value,
        public readonly string $reason,
        public readonly ?string $variant,
        public readonly array $metadata,
    ) {
    }
}
