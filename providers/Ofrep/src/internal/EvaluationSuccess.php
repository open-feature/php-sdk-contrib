<?php

declare(strict_types=1);

namespace OpenFeature\Providers\Ofrep\internal;

/**
 * A successful (HTTP 200) OFREP evaluation.
 *
 * Internal to this package: not part of the public API and may change without notice.
 */
final class EvaluationSuccess
{
    /**
     * @param bool $hasValue False when the response carried no `value` (the spec's
     *     `codeDefaultFlag`), meaning the caller's default value should be used.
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
