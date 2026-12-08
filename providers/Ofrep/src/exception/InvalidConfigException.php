<?php

declare(strict_types=1);

namespace OpenFeature\Providers\Ofrep\exception;

use InvalidArgumentException;

/**
 * Thrown when an {@see \OpenFeature\Providers\Ofrep\OfrepConfig} is constructed with invalid options.
 */
class InvalidConfigException extends InvalidArgumentException
{
}
