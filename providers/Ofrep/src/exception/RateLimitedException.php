<?php

declare(strict_types=1);

namespace OpenFeature\Providers\Ofrep\exception;

use OpenFeature\interfaces\provider\ErrorCode;

use function gmdate;

use const DATE_RFC3339;

/**
 * The OFREP service answered 429, or an earlier 429 asked us not to call it before a given time.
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
     * Unix timestamp before which no further requests are sent, if the service provided one.
     */
    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }
}
