<?php

declare(strict_types=1);

namespace OpenFeature\Providers\Ofrep\exception;

use OpenFeature\interfaces\provider\ErrorCode;

use function gmdate;

use const DATE_RFC3339;

/**
 * Thrown on a 429, and while an earlier 429's `Retry-After` time hasn't passed.
 */
class RateLimitedException extends OfrepException
{
    public function __construct(private readonly ?int $retryAfter)
    {
        $message = $retryAfter === null
            ? 'Rate limited by the OFREP service'
            : 'Rate limited by the OFREP service until ' . gmdate(DATE_RFC3339, $retryAfter);

        parent::__construct(ErrorCode::GENERAL(), $message);
    }

    /**
     * Unix time when requests resume, or null if the service sent no usable `Retry-After`.
     */
    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }
}
