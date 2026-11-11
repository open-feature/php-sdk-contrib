<?php

declare(strict_types=1);

namespace OpenFeature\Providers\Ofrep\Test\unit;

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

use function array_shift;
use function count;

/**
 * A PSR-18 client that replays queued responses (or exceptions) and records every request it receives.
 */
final class RecordingHttpClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<ResponseInterface|ClientExceptionInterface> */
    private array $queue;

    public function __construct(ResponseInterface | ClientExceptionInterface ...$responses)
    {
        $this->queue = $responses;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        $next = array_shift($this->queue);
        if ($next === null) {
            throw new RuntimeException('No response queued for ' . $request->getUri());
        }
        if ($next instanceof ClientExceptionInterface) {
            throw $next;
        }

        return $next;
    }

    public function lastRequest(): RequestInterface
    {
        $last = $this->requests[count($this->requests) - 1] ?? null;
        if ($last === null) {
            throw new RuntimeException('No request was sent');
        }

        return $last;
    }
}
