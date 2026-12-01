<?php

namespace Omnipay\GlobalPayments\Tests\Message;

use Omnipay\Common\Exception\InvalidRequestException;
use Omnipay\GlobalPayments\Tests\TestCase;

class RefundAndVoidTest extends TestCase
{
    const SALE_ID = 'TRN_Cean1DAySpbCi5NiFvCZBbnvqW2IQX_00123456';

    public function testPartialRefund(): void
    {
        $this->queueFixture('token_success');
        $this->queueFixture('refund_captured');

        $response = $this->gateway->refund([
            'transactionReference' => self::SALE_ID,
            'amount'               => '5.00',
            'currency'             => 'CAD',
        ])->send();

        $request = $this->http->lastRequest();
        $this->assertSame('https://apis.sandbox.globalpay.com/ucp/transactions/' . self::SALE_ID . '/refund', (string) $request->getUri());
        $this->assertSame(['amount' => '500'], $this->requestBody($request));

        $this->assertTrue($response->isSuccessful());
        $this->assertSame('TRN_RFD1DAySpbCi5NiFvCZBbnvqW2IQX_00123456', $response->getTransactionReference());
        $this->assertSame('REFUND', $response->getData()['type']);
    }

    public function testFullRefundSendsEmptyObject(): void
    {
        $this->queueFixture('token_success');
        $this->queueFixture('refund_captured');

        $this->gateway->refund(['transactionReference' => self::SALE_ID])->send();

        $this->assertSame('{}', (string) $this->http->lastRequest()->getBody());
    }

    public function testRefundReference(): void
    {
        $data = $this->gateway->refund([
            'transactionReference' => self::SALE_ID,
            'transactionId'        => 777,
        ])->getData();

        $this->assertSame(['reference' => '00000777'], $data);
    }

    public function testOverRefundIsReported(): void
    {
        $this->queueFixture('token_success');
        $this->queueFixture('error_refund_over_limit', 400);

        $response = $this->gateway->refund(['transactionReference' => self::SALE_ID, 'amount' => '999.00', 'currency' => 'CAD'])->send();

        $this->assertFalse($response->isSuccessful());
        $this->assertSame('You may only refund up to 100% of the original amount (INVALID_REQUEST_DATA 40087)', $response->getMessage());
    }

    public function testRefundNeedsTransactionReference(): void
    {
        $this->expectException(InvalidRequestException::class);

        $this->gateway->refund(['amount' => '5.00', 'currency' => 'CAD'])->getData();
    }

    public function testVoid(): void
    {
        $this->queueFixture('token_success');
        $this->queueFixture('reversal_reversed');

        $response = $this->gateway->void([
            'transactionReference' => self::SALE_ID,
            'reversalReason'       => 'mistake',
        ])->send();

        $request = $this->http->lastRequest();
        $this->assertSame('https://apis.sandbox.globalpay.com/ucp/transactions/' . self::SALE_ID . '/reversal', (string) $request->getUri());
        $this->assertSame(['reversal_reason' => 'MISTAKE'], $this->requestBody($request));

        $this->assertTrue($response->isSuccessful());
        $this->assertSame('REVERSED', $response->getStatus());
    }

    public function testCapturedStatusIsNotASuccessfulVoid(): void
    {
        $this->queueFixture('token_success');
        $this->queueFixture('sale_captured');

        $this->assertFalse($this->gateway->void(['transactionReference' => self::SALE_ID])->send()->isSuccessful());
    }

    public function testReferenceInPathIsEncoded(): void
    {
        $this->queueFixture('token_success');
        $this->queueFixture('reversal_reversed');

        $this->gateway->void(['transactionReference' => 'my ref/1'])->send();

        $this->assertStringEndsWith('/transactions/my%20ref%2F1/reversal', (string) $this->http->lastRequest()->getUri());
    }
}
