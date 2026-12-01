<?php

namespace Omnipay\GlobalPayments\Message;

use Omnipay\Common\Message\AbstractResponse;
use Omnipay\Common\Message\RequestInterface;

class AccessTokenResponse extends AbstractResponse
{
    public function __construct(RequestInterface $request, array $data, protected int $statusCode = 200)
    {
        unset($data['_httpStatus']);
        parent::__construct($request, $data);
    }

    public function isSuccessful(): bool
    {
        return $this->statusCode >= 200 && $this->statusCode < 300 && !empty($this->data['token']);
    }

    public function getToken(): ?string
    {
        return $this->data['token'] ?? null;
    }

    public function getSecondsToExpire(): ?int
    {
        return isset($this->data['seconds_to_expire']) ? (int) $this->data['seconds_to_expire'] : null;
    }

    public function getMerchantId(): ?string
    {
        return $this->data['scope']['merchant_id'] ?? null;
    }

    /**
     * @return array<array{id: string, name: string, permissions?: string[]}>
     */
    public function getAccounts(): array
    {
        return $this->data['scope']['accounts'] ?? [];
    }

    public function getMessage(): ?string
    {
        return $this->isSuccessful() ? null : AbstractRequest::describeError($this->data + ['_httpStatus' => $this->statusCode]);
    }

    public function getHttpStatusCode(): int
    {
        return $this->statusCode;
    }
}
