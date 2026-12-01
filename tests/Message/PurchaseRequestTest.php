<?php

namespace Omnipay\GlobalPayments\Tests\Message;

use Omnipay\Common\Exception\InvalidCreditCardException;
use Omnipay\Common\Exception\InvalidRequestException;
use Omnipay\GlobalPayments\Tests\TestCase;

class PurchaseRequestTest extends TestCase
{
    public function testBuildsMotoSaleFromHapiParameters(): void
    {
        $data = $this->gateway->purchase($this->hapiPurchaseParams())->getData();

        $this->assertSame([
            'channel'      => 'CNP',
            'type'         => 'SALE',
            'capture_mode' => 'AUTO',
            'amount'       => '1999',
            'currency'     => 'CAD',
            'reference'    => '00123456',
            'country'      => 'CA',
            'description'  => '123456JSmith011226Toronto',
            'payment_method' => [
                'name'       => 'John Smith',
                'entry_mode' => 'MOTO',
                'card'       => [
                    'number'          => '4263970000005262',
                    'expiry_month'    => '05',
                    'expiry_year'     => '39',
                    'cvv'             => '599',
                    'cvv_indicator'   => 'PRESENT',
                    'avs_address'     => '123 Main St',
                    'avs_postal_code' => 'M5V 2T6',
                ],
            ],
        ], $data);
    }

    public function testAmountIsSentInCentsWithoutFloatDrift(): void
    {
        foreach ([[0.29, '29'], [19.99, '1999'], [1234.56, '123456'], [(float) (1005 / 100.00), '1005']] as [$amount, $expected]) {
            $data = $this->gateway->purchase($this->hapiPurchaseParams(['amount' => $amount]))->getData();
            $this->assertSame($expected, $data['amount'], "amount {$amount}");
        }
    }

    public function testFourDigitYearAndSingleDigitMonthAreNormalised(): void
    {
        $data = $this->gateway->purchase($this->hapiPurchaseParams([
            'card' => ['expiryMonth' => 1, 'expiryYear' => 2039],
        ]))->getData();

        $this->assertSame('01', $data['payment_method']['card']['expiry_month']);
        $this->assertSame('39', $data['payment_method']['card']['expiry_year']);
    }

    public function testReferenceRules(): void
    {
        $ref = fn ($id) => $this->gateway->purchase($this->hapiPurchaseParams(['transactionId' => $id]))->getData()['reference'];

        $this->assertSame('00000042', $ref(42));                      // GP minimum is 8 chars
        $this->assertSame('12345678', $ref(12345678));
        $this->assertSame('ORDER-1-2', $ref('ORDER 1/2'));            // unsafe characters replaced
        $this->assertSame(str_repeat('A', 50), $ref(str_repeat('A', 60))); // GP maximum is 50
    }

    public function testDescriptionIsCutAt50(): void
    {
        $data = $this->gateway->purchase($this->hapiPurchaseParams(['description' => str_repeat('x', 80)]))->getData();

        $this->assertSame(50, strlen($data['description']));
    }

    public function testEmptyOptionalFieldsAreLeftOut(): void
    {
        $params = $this->hapiPurchaseParams(['description' => '']);
        $params['card']['cvv'] = '';
        $params['card']['address1'] = null;
        $params['card']['postcode'] = '  ';

        $data = $this->gateway->purchase($params)->getData();

        $this->assertArrayNotHasKey('description', $data);
        $this->assertArrayNotHasKey('account_name', $data);
        $this->assertSame([
            'number'        => '4263970000005262',
            'expiry_month'  => '05',
            'expiry_year'   => '39',
            'cvv_indicator' => 'NOT_PRESENT',
        ], $data['payment_method']['card']);
    }

    public function testExplicitAccountNameIsSent(): void
    {
        $this->gateway->setAccountName('internet');

        $data = $this->gateway->purchase($this->hapiPurchaseParams())->getData();

        $this->assertSame('internet', $data['account_name']);
    }

    public function testCountryIsRequired(): void
    {
        $this->gateway->setCountry('');

        $this->expectException(InvalidRequestException::class);
        $this->expectExceptionMessage('The country parameter is required');

        $this->gateway->purchase($this->hapiPurchaseParams())->getData();
    }

    public function testInvalidCardIsRejectedBeforeSending(): void
    {
        $this->expectException(InvalidCreditCardException::class);

        $this->gateway->purchase($this->hapiPurchaseParams(['card' => ['number' => '4263970000005263']]))->getData();
    }

    public function testSendGetsTokenThenPostsSaleWithPickedAccount(): void
    {
        $this->queueFixture('token_success');
        $this->queueFixture('sale_captured');

        $response = $this->gateway->purchase($this->hapiPurchaseParams())->send();

        $this->assertCount(2, $this->http->requests);
        [$tokenRequest, $saleRequest] = $this->http->requests;

        $this->assertStringEndsWith('/ucp/accesstoken', (string) $tokenRequest->getUri());
        $this->assertSame('POST', $saleRequest->getMethod());
        $this->assertSame('https://apis.sandbox.globalpay.com/ucp/transactions', (string) $saleRequest->getUri());
        $this->assertSame('Bearer r1SzGAx2K9z5FNiMHkrapfRh8BC8', $saleRequest->getHeaderLine('Authorization'));
        $this->assertSame('2021-03-22', $saleRequest->getHeaderLine('X-GP-Version'));
        $this->assertFalse($saleRequest->hasHeader('X-GP-Idempotency'));

        // "transaction_processing", not the _hpp / _dcc TRA_ accounts listed before it
        $body = $this->requestBody($saleRequest);
        $this->assertSame('transaction_processing', $body['account_name']);
        $this->assertSame('account_name', array_key_first($body));

        $this->assertTrue($response->isSuccessful());
    }

    public function testFallsBackToFirstTraAccountWhenNoneIsCalledTransactionProcessing(): void
    {
        $token = json_decode(file_get_contents(__DIR__ . '/../Fixtures/token_success.json'), true);
        $token['scope']['accounts'] = [
            ['id' => 'TKA_1', 'name' => 'tokenization'],
            ['id' => 'TRA_2', 'name' => 'internet'],
            ['id' => 'TRA_3', 'name' => 'moto'],
        ];
        $this->queueResponse(200, json_encode($token));
        $this->queueFixture('sale_captured');

        $this->gateway->purchase($this->hapiPurchaseParams())->send();

        $this->assertSame('internet', $this->requestBody($this->http->lastRequest())['account_name']);
    }

    public function testConfiguredAccountNameWinsAndIsMatchedCaseInsensitively(): void
    {
        $this->gateway->setAccountName('TRANSACTION_PROCESSING_DCC');
        $this->queueFixture('token_success');
        $this->queueFixture('sale_captured');

        $this->gateway->purchase($this->hapiPurchaseParams())->send();

        // Sent exactly as configured; the scope match only matters for choosing the default
        $this->assertSame('TRANSACTION_PROCESSING_DCC', $this->requestBody($this->http->lastRequest())['account_name']);
    }

    public function testTokenIsReusedAcrossRequests(): void
    {
        $this->queueFixture('token_success');
        $this->queueFixture('sale_captured');
        $this->queueFixture('sale_captured');

        $this->gateway->purchase($this->hapiPurchaseParams())->send();
        $this->gateway->purchase($this->hapiPurchaseParams(['transactionId' => 123457]))->send();

        $this->assertCount(3, $this->http->requests);
        $this->assertStringEndsWith('/transactions', (string) $this->http->requests[2]->getUri());
    }

    public function testExpiredTokenIsRefreshedAndRequestRetriedOnce(): void
    {
        $this->queueFixture('token_success');
        $this->queueFixture('error_not_authenticated', 401);
        $this->queueFixture('token_success');
        $this->queueFixture('sale_captured');

        $response = $this->gateway->purchase($this->hapiPurchaseParams())->send();

        $this->assertCount(4, $this->http->requests);
        $this->assertStringEndsWith('/accesstoken', (string) $this->http->requests[2]->getUri());
        $this->assertTrue($response->isSuccessful());
    }

    public function testSecond401IsReturnedNotRetriedForever(): void
    {
        $this->queueFixture('token_success');
        $this->queueFixture('error_not_authenticated', 401);
        $this->queueFixture('token_success');
        $this->queueFixture('error_not_authenticated', 401);

        $response = $this->gateway->purchase($this->hapiPurchaseParams())->send();

        $this->assertCount(4, $this->http->requests);
        $this->assertFalse($response->isSuccessful());
        $this->assertSame('Access token expired (NOT_AUTHENTICATED 40002)', $response->getMessage());
    }

    public function testRejectedCredentialsComeBackAsFailedResponse(): void
    {
        $this->queueFixture('token_invalid', 403);

        $response = $this->gateway->purchase($this->hapiPurchaseParams())->send();

        $this->assertCount(1, $this->http->requests);
        $this->assertFalse($response->isSuccessful());
        $this->assertFalse($response->isDeclined());
        $this->assertSame(403, $response->getHttpStatusCode());
        $this->assertSame('Credentials not recognized to create access token. (ACTION_NOT_AUTHORIZED 40004)', $response->getMessage());
        $this->assertSame('40004', $response->getCode());
    }

    public function testPreSuppliedAccessTokenSkipsTokenCall(): void
    {
        $this->queueFixture('sale_captured');

        $this->gateway->purchase($this->hapiPurchaseParams(['accessToken' => 'abc123']))->send();

        $this->assertCount(1, $this->http->requests);
        $this->assertSame('Bearer abc123', $this->http->lastRequest()->getHeaderLine('Authorization'));
    }

    public function testIdempotencyKeyHeader(): void
    {
        $this->queueFixture('token_success');
        $this->queueFixture('sale_captured');

        $this->gateway->purchase($this->hapiPurchaseParams(['idempotencyKey' => 'txn-123456']))->send();

        $this->assertFalse($this->http->requests[0]->hasHeader('X-GP-Idempotency'));
        $this->assertSame('txn-123456', $this->http->lastRequest()->getHeaderLine('X-GP-Idempotency'));
    }

    public function testProductionHostWhenNotInTestMode(): void
    {
        $this->gateway->setTestMode(false);
        $this->queueFixture('token_success');
        $this->queueFixture('sale_captured');

        $this->gateway->purchase($this->hapiPurchaseParams())->send();

        $this->assertSame('https://apis.globalpay.com/ucp/accesstoken', (string) $this->http->requests[0]->getUri());
        $this->assertSame('https://apis.globalpay.com/ucp/transactions', (string) $this->http->requests[1]->getUri());
    }
}
