<?php

namespace Omnipay\GlobalPayments\Tests;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * PSR-18 client that records requests and replays queued responses (or throws queued exceptions).
 */
class MockHttpClient implements ClientInterface
{
    /** @var RequestInterface[] */
    public array $requests = [];

    /** @var array<ResponseInterface|\Throwable> */
    private array $queue = [];

    public function queue(ResponseInterface|\Throwable $response): void
    {
        $this->queue[] = $response;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        if (!$this->queue) {
            throw new \LogicException('No mock response queued for ' . $request->getMethod() . ' ' . $request->getUri());
        }

        $next = array_shift($this->queue);
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    public function lastRequest(): RequestInterface
    {
        return end($this->requests);
    }
}
