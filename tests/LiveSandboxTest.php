<?php

namespace Omnipay\GlobalPayments\Tests;

use Omnipay\GlobalPayments\Gateway;
use Omnipay\GlobalPayments\Message\AbstractRequest;
use Omnipay\Omnipay;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase as BaseTestCase;

/**
 * Real HTTP against the GP API sandbox. Skipped unless GP_LIVE_TEST=1 and credentials are set:
 *
 *   set -a && . ./.env && set +a && GP_LIVE_TEST=1 vendor/bin/phpunit --group live
 *
 * Always uses the sandbox host, which cannot move real money.
 */
#[Group('live')]
class LiveSandboxTest extends BaseTestCase
{
    private Gateway $gateway;
    private string $currency;

    protected function setUp(): void
    {
        if (getenv('GP_LIVE_TEST') !== '1' || !getenv('GP_APP_ID') || !getenv('GP_APP_KEY')) {
            $this->markTestSkipped('Set GP_LIVE_TEST=1, GP_APP_ID and GP_APP_KEY to run sandbox tests.');
        }

        AbstractRequest::clearTokenCache();

        $this->currency = getenv('GP_CURRENCY') ?: 'CAD';
        $this->gateway  = Omnipay::create('GlobalPayments');
        $this->gateway->setTestMode(true);
        $this->gateway->setAppId((string) getenv('GP_APP_ID'));
        $this->gateway->setAppKey((string) getenv('GP_APP_KEY'));
        $this->gateway->setAccountName(getenv('GP_ACCOUNT_NAME') ?: '');
        $this->gateway->setCountry(getenv('GP_COUNTRY') ?: 'CA');
    }

    private function sale(string $number, string $amount = '10.00', string $cvv = '599')
    {
        return $this->gateway->purchase([
            'transactionId' => 'PHPUNIT-' . time() . '-' . random_int(100, 999),
            'description'   => 'omnipay-globalpayments phpunit',
            'amount'        => $amount,
            'currency'      => $this->currency,
            'card'          => [
                'firstName'   => 'John',
                'lastName'    => 'Smith',
                'number'      => $number,
                'expiryMonth' => '05',
                'expiryYear'  => '39',
                'cvv'         => $cvv,
                'address1'    => '123 Main St',
                'postcode'    => 'M5V 2T6',
            ],
        ])->send();
    }

    public function testSaleThenPartialAndFinalRefund(): void
    {
        $sale = $this->sale('4263970000005262');

        $this->assertTrue($sale->isSuccessful(), (string) $sale->getMessage());
        $this->assertSame('CAPTURED', $sale->getStatus());
        $this->assertStringStartsWith('TRN_', $sale->getTransactionReference());

        $id = $sale->getTransactionReference();

        $partial = $this->gateway->refund(['transactionReference' => $id, 'amount' => '4.00', 'currency' => $this->currency])->send();
        $this->assertTrue($partial->isSuccessful(), (string) $partial->getMessage());
        $this->assertSame('400', $partial->getData()['amount']);

        $rest = $this->gateway->refund(['transactionReference' => $id, 'amount' => '6.00', 'currency' => $this->currency])->send();
        $this->assertTrue($rest->isSuccessful(), (string) $rest->getMessage());
    }

    public function testSaleThenReversal(): void
    {
        $sale = $this->sale('5425230000004415');
        $this->assertTrue($sale->isSuccessful(), (string) $sale->getMessage());

        $void = $this->gateway->void(['transactionReference' => $sale->getTransactionReference()])->send();
        $this->assertTrue($void->isSuccessful(), (string) $void->getMessage());
        $this->assertSame('REVERSED', $void->getStatus());
    }

    public function testDeclinedCard(): void
    {
        $sale = $this->sale('4000120000001154');

        $this->assertFalse($sale->isSuccessful());
        $this->assertTrue($sale->isDeclined(), (string) $sale->getMessage());
        $this->assertSame('101', $sale->getCode());
        $this->assertNotEmpty($sale->getMessage());
    }

    public function testWrongAppKeyIsReportedNotThrown(): void
    {
        $this->gateway->setAppKey('definitely-wrong');

        $sale = $this->sale('4263970000005262');

        $this->assertFalse($sale->isSuccessful());
        $this->assertSame(403, $sale->getHttpStatusCode());
        $this->assertSame('40004', $sale->getCode());
    }
}
