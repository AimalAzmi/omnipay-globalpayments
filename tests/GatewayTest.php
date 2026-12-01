<?php

namespace Omnipay\GlobalPayments\Tests;

use Omnipay\GlobalPayments\Gateway;
use Omnipay\GlobalPayments\Message\PurchaseRequest;
use Omnipay\GlobalPayments\Message\RefundRequest;
use Omnipay\GlobalPayments\Message\VoidRequest;
use Omnipay\Omnipay;

class GatewayTest extends TestCase
{
    public function testOmnipayFactoryFindsGateway(): void
    {
        $gateway = Omnipay::create('GlobalPayments');

        $this->assertInstanceOf(Gateway::class, $gateway);
        $this->assertSame('GlobalPayments', $gateway->getName());
    }

    public function testDefaults(): void
    {
        $gateway = Omnipay::create('GlobalPayments');

        $this->assertSame('2021-03-22', $gateway->getApiVersion());
        $this->assertSame('MOTO', $gateway->getEntryMode());
        $this->assertSame('', $gateway->getAccountName());
        $this->assertFalse($gateway->getTestMode());
    }

    public function testEndpointFollowsTestMode(): void
    {
        $gateway = Omnipay::create('GlobalPayments');
        $this->assertSame('https://apis.globalpay.com/ucp', $gateway->getEndpoint());

        $gateway->setTestMode(true);
        $this->assertSame('https://apis.sandbox.globalpay.com/ucp', $gateway->getEndpoint());

        $gateway->setBaseUrl('https://example.test/ucp/');
        $this->assertSame('https://example.test/ucp', $gateway->getEndpoint());
    }

    public function testNullCredentialsDoNotThrow(): void
    {
        $gateway = Omnipay::create('GlobalPayments');
        $gateway->setAppId(null);
        $gateway->setAppKey(null);
        $gateway->setAccountName(null);

        $this->assertSame('', $gateway->getAppId());
        $this->assertSame('', $gateway->getAppKey());
    }

    public function testRequestFactories(): void
    {
        $this->assertInstanceOf(PurchaseRequest::class, $this->gateway->purchase());
        $this->assertInstanceOf(RefundRequest::class, $this->gateway->refund());
        $this->assertInstanceOf(VoidRequest::class, $this->gateway->void());
    }

    public function testGatewaySettingsReachRequests(): void
    {
        $this->gateway->setAccountName('internet');
        $this->gateway->setEntryMode('PHONE');

        /** @var PurchaseRequest $request */
        $request = $this->gateway->purchase($this->hapiPurchaseParams());

        $this->assertSame('CA', $request->getCountry());
        $this->assertSame('PHONE', $request->getEntryMode());
        $this->assertSame('internet', $request->getAccountName());
        $this->assertSame('https://apis.sandbox.globalpay.com/ucp', $request->getEndpoint());
    }
}
