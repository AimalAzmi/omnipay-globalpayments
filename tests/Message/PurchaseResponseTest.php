<?php

namespace Omnipay\GlobalPayments\Tests\Message;

use Omnipay\GlobalPayments\Message\PurchaseResponse;
use Omnipay\GlobalPayments\Tests\TestCase;

class PurchaseResponseTest extends TestCase
{
    private function respond(string $fixture, int $status = 200): PurchaseResponse
    {
        $this->queueFixture('token_success');
        $this->queueFixture($fixture, $status);

        return $this->gateway->purchase($this->hapiPurchaseParams())->send();
    }

    public function testApproved(): void
    {
        $response = $this->respond('sale_captured');

        $this->assertTrue($response->isSuccessful());
        $this->assertFalse($response->isRedirect());
        $this->assertFalse($response->isDeclined());
        $this->assertSame('TRN_Cean1DAySpbCi5NiFvCZBbnvqW2IQX_00123456', $response->getTransactionReference());
        $this->assertSame('00123456', $response->getTransactionId());
        $this->assertSame('CAPTURED', $response->getStatus());
        $this->assertSame('SUCCESS', $response->getResultCode());
        $this->assertSame('00', $response->getCode());
        $this->assertSame('12345', $response->getAuthorizationCode());
        $this->assertSame('[ test system ] AUTHORISED', $response->getMessage());
        $this->assertSame(200, $response->getHttpStatusCode());
        $this->assertArrayNotHasKey('_httpStatus', $response->getData());
    }

    public function testDeclineIsHttp200ButNotSuccessful(): void
    {
        $response = $this->respond('sale_declined');

        $this->assertFalse($response->isSuccessful());
        $this->assertTrue($response->isDeclined());
        $this->assertSame('DECLINED', $response->getStatus());
        $this->assertSame('101', $response->getCode());
        $this->assertNull($response->getAuthorizationCode());
        $this->assertSame('[ test system ] DECLINED', $response->getMessage());
        $this->assertSame('TRN_aUZq8cKq57ur5RyiI9PQwQJheFxVXI_00123457', $response->getTransactionReference());
    }

    public function testValidationError(): void
    {
        $response = $this->respond('error_invalid_card', 400);

        $this->assertFalse($response->isSuccessful());
        $this->assertFalse($response->isDeclined());
        $this->assertNull($response->getTransactionReference());
        $this->assertSame('INVALID_REQUEST_DATA', $response->getErrorCode());
        $this->assertSame('40085', $response->getDetailedErrorCode());
        $this->assertSame('40085', $response->getCode());
        $this->assertSame('Security Code/CVV2/CVC must be 3 digits (INVALID_REQUEST_DATA 40085)', $response->getMessage());
    }

    public function testTimeoutIsFlaggedAsUnknownOutcome(): void
    {
        $response = $this->respond('error_timeout', 504);

        $this->assertFalse($response->isSuccessful());
        $this->assertTrue($response->isTimeout());
    }

    public function testNonJsonBodyStillGivesAMessage(): void
    {
        $this->queueFixture('token_success');
        $this->queueResponse(502, '<html>Bad Gateway</html>', ['Content-Type' => 'text/html']);

        $response = $this->gateway->purchase($this->hapiPurchaseParams())->send();

        $this->assertFalse($response->isSuccessful());
        $this->assertSame('HTTP 502 from gateway', $response->getMessage());
    }

    public function testApprovedStatusWithoutSuccessResultIsNotTrusted(): void
    {
        $body = json_decode(file_get_contents(__DIR__ . '/../Fixtures/sale_captured.json'), true);
        $body['action']['result_code'] = 'DECLINED';

        $this->queueFixture('token_success');
        $this->queueResponse(200, json_encode($body));

        $this->assertFalse($this->gateway->purchase($this->hapiPurchaseParams())->send()->isSuccessful());
    }
}
