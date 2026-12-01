<?php

namespace Omnipay\GlobalPayments\Tests;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Omnipay\Common\Http\PsrClient;
use Omnipay\GlobalPayments\Gateway;
use Omnipay\GlobalPayments\Message\AbstractRequest;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Psr\Http\Message\RequestInterface;

abstract class TestCase extends BaseTestCase
{
    protected MockHttpClient $http;
    protected Gateway $gateway;

    protected function setUp(): void
    {
        AbstractRequest::clearTokenCache();

        $this->http = new MockHttpClient();
        $factory    = new HttpFactory();

        $this->gateway = new Gateway(new PsrClient($this->http, $factory, $factory));
        $this->gateway->setAppId('TESTAPPID0000000000000000000000000');
        $this->gateway->setAppKey('test-app-key');
        $this->gateway->setCountry('CA');
        $this->gateway->setTestMode(true);
    }

    protected function tearDown(): void
    {
        AbstractRequest::clearTokenCache();
    }

    protected function queueFixture(string $name, int $status = 200): void
    {
        $this->queueResponse($status, file_get_contents(__DIR__ . '/Fixtures/' . $name . '.json'));
    }

    protected function queueResponse(int $status, string $body, array $headers = ['Content-Type' => 'application/json']): void
    {
        $this->http->queue(new Response($status, $headers, $body));
    }

    protected function requestBody(RequestInterface $request): array
    {
        return json_decode((string) $request->getBody(), true);
    }

    /**
     * The parameters hapi's TransactionController passes to purchase() (amount in dollars,
     * 2-digit expiry year as Xena sends it).
     */
    protected function hapiPurchaseParams(array $overrides = []): array
    {
        return array_replace_recursive([
            'transactionId' => 123456,
            'customerId'    => 42,
            'description'   => '123456JSmith011226Toronto',
            'amount'        => (float) (1999 / 100.00),
            'currency'      => 'CAD',
            'card'          => [
                'firstName'   => 'John',
                'lastName'    => 'Smith',
                'number'      => '4263970000005262',
                'expiryMonth' => '05',
                'expiryYear'  => '39',
                'cvv'         => '599',
                'address1'    => '123 Main St',
                'city'        => 'Toronto',
                'postcode'    => 'M5V 2T6',
                'state'       => 'ON',
                'country'     => 'CA',
            ],
        ], $overrides);
    }
}
