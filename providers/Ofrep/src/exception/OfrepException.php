<?php

declare(strict_types=1);

namespace OpenFeature\Providers\Ofrep\exception;

use Exception;
use OpenFeature\interfaces\provider\ErrorCode;
use Throwable;

/**
 * An evaluation failure, carrying the OpenFeature error code to report.
 *
 * The provider never lets this escape a resolve call; it is converted into a
 * resolution error and the caller's default value is returned instead.
 */
class OfrepException extends Exception
{
    /**
     * @param array<string, bool|string|int|float> $flagMetadata
     */
    public function __construct(
        private readonly ErrorCode $errorCode,
        string $message,
        private readonly array $flagMetadata = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function getErrorCode(): ErrorCode
    {
        return $this->errorCode;
    }

    /**
     * @return array<string, bool|string|int|float>
     */
    public function getFlagMetadata(): array
    {
        return $this->flagMetadata;
    }
}
