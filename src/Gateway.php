<?php

namespace Omnipay\GlobalPayments;

use Omnipay\Common\AbstractGateway;
use Omnipay\Common\Message\RequestInterface;
use Omnipay\GlobalPayments\Message\AccessTokenRequest;
use Omnipay\GlobalPayments\Message\PurchaseRequest;
use Omnipay\GlobalPayments\Message\RefundRequest;
use Omnipay\GlobalPayments\Message\VoidRequest;

/**
 * Global Payments GP API gateway (https://developer.globalpayments.com/).
 *
 * Credentials come from the app created on the developer portal:
 *   appId        — App ID
 *   appKey       — App Key (secret; never sent, only used to sign the access token nonce)
 *   accountName  — optional transaction processing account name, when the app has more than one
 *
 * Sandbox and production are separate hosts with separate apps. testMode selects the sandbox;
 * baseUrl overrides the host entirely.
 */
class Gateway extends AbstractGateway
{
    public const SANDBOX_URL    = 'https://apis.sandbox.globalpay.com/ucp';
    public const PRODUCTION_URL = 'https://apis.globalpay.com/ucp';

    public function getName(): string
    {
        return 'GlobalPayments';
    }

    public function getDefaultParameters(): array
    {
        return [
            'appId'       => '',
            'appKey'      => '',
            'accountName' => '',
            'apiVersion'  => '2021-03-22',
            'baseUrl'     => '',
            'country'     => '',
            'entryMode'   => 'MOTO',
            'testMode'    => false,
        ];
    }

    /**
     * The merchant's country (ISO 3166 alpha-2, e.g. "CA"), sent on every sale.
     */
    public function getCountry(): string
    {
        return (string) $this->getParameter('country');
    }

    public function setCountry(?string $value): static
    {
        return $this->setParameter('country', (string) $value);
    }

    /**
     * How the card details were captured: MOTO (default), PHONE, MAIL or ECOM.
     */
    public function getEntryMode(): string
    {
        return (string) $this->getParameter('entryMode');
    }

    public function setEntryMode(?string $value): static
    {
        return $this->setParameter('entryMode', (string) $value);
    }

    public function getAppId(): string
    {
        return (string) $this->getParameter('appId');
    }

    public function setAppId(?string $value): static
    {
        return $this->setParameter('appId', (string) $value);
    }

    public function getAppKey(): string
    {
        return (string) $this->getParameter('appKey');
    }

    public function setAppKey(?string $value): static
    {
        return $this->setParameter('appKey', (string) $value);
    }

    public function getAccountName(): string
    {
        return (string) $this->getParameter('accountName');
    }

    public function setAccountName(?string $value): static
    {
        return $this->setParameter('accountName', (string) $value);
    }

    public function getApiVersion(): string
    {
        return (string) $this->getParameter('apiVersion');
    }

    public function setApiVersion(?string $value): static
    {
        return $this->setParameter('apiVersion', (string) $value);
    }

    public function getBaseUrl(): string
    {
        return (string) $this->getParameter('baseUrl');
    }

    public function setBaseUrl(?string $value): static
    {
        return $this->setParameter('baseUrl', (string) $value);
    }

    /**
     * The host requests go to: baseUrl if set, else sandbox in test mode, else production.
     */
    public function getEndpoint(): string
    {
        return rtrim($this->getBaseUrl() ?: ($this->getTestMode() ? self::SANDBOX_URL : self::PRODUCTION_URL), '/');
    }

    public function accessToken(array $parameters = []): RequestInterface
    {
        return $this->createRequest(AccessTokenRequest::class, $parameters);
    }

    public function purchase(array $parameters = []): RequestInterface
    {
        return $this->createRequest(PurchaseRequest::class, $parameters);
    }

    public function refund(array $parameters = []): RequestInterface
    {
        return $this->createRequest(RefundRequest::class, $parameters);
    }

    public function void(array $parameters = []): RequestInterface
    {
        return $this->createRequest(VoidRequest::class, $parameters);
    }
}
