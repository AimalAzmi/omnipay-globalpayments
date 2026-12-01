<?php

namespace Omnipay\GlobalPayments\Message;

/**
 * Internal: /accesstoken did not return a token. Carries the error body so it can be
 * handed back as the response to the transaction that needed the token.
 */
final class AccessTokenFailed extends \RuntimeException
{
    public function __construct(public readonly array $body)
    {
        parent::__construct('Global Payments access token request failed: ' . AbstractRequest::describeError($body));
    }
}
