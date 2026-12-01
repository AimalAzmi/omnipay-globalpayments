<?php

namespace Omnipay\GlobalPayments\Message;

/**
 * POST /accesstoken on its own, bypassing the token cache.
 *
 * Transactions fetch tokens automatically, so this is only needed to check credentials
 * or see which accounts an app can use.
 */
class AccessTokenRequest extends AbstractRequest
{
    public function getData(): array
    {
        $this->requireNonEmpty('appId', 'appKey');

        return [];
    }

    public function sendData(mixed $data): AccessTokenResponse
    {
        $body = $this->requestAccessToken();

        return $this->response = new AccessTokenResponse($this, $body, $body['_httpStatus']);
    }
}
