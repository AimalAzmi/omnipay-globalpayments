<?php

namespace Omnipay\GlobalPayments\Tests\Message;

use Omnipay\Common\Exception\InvalidRequestException;
use Omnipay\GlobalPayments\Tests\TestCase;

class AccessTokenTest extends TestCase
{
    public function testTokenRequestIsSignedWithNonceAndAppKey(): void
    {
        $this->queueFixture('token_success');

        $response = $this->gateway->accessToken()->send();

        $request = $this->http->lastRequest();
        $body    = $this->requestBody($request);

        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://apis.sandbox.globalpay.com/ucp/accesstoken', (string) $request->getUri());
        $this->assertSame('2021-03-22', $request->getHeaderLine('X-GP-Version'));
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertFalse($request->hasHeader('Authorization'));

        $this->assertSame('TESTAPPID0000000000000000000000000', $body['app_id']);
        $this->assertSame('client_credentials', $body['grant_type']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $body['nonce']);
        $this->assertSame(hash('sha512', $body['nonce'] . 'test-app-key'), $body['secret']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{128}$/', $body['secret']);
        $this->assertArrayNotHasKey('app_key', $body);

        $this->assertTrue($response->isSuccessful());
        $this->assertSame('r1SzGAx2K9z5FNiMHkrapfRh8BC8', $response->getToken());
        $this->assertSame(3600, $response->getSecondsToExpire());
        $this->assertSame('MER_7e3e2c7df34f42819b3edee31022ee3f', $response->getMerchantId());
        $this->assertCount(5, $response->getAccounts());
    }

    public function testRejectedCredentials(): void
    {
        $this->queueFixture('token_invalid', 403);

        $response = $this->gateway->accessToken()->send();

        $this->assertFalse($response->isSuccessful());
        $this->assertSame(403, $response->getHttpStatusCode());
        $this->assertSame(
            'Credentials not recognized to create access token. (ACTION_NOT_AUTHORIZED 40004)',
            $response->getMessage()
        );
    }

    public function testMissingAppKeyFailsBeforeSending(): void
    {
        $this->gateway->setAppKey('');

        $this->expectException(InvalidRequestException::class);
        $this->expectExceptionMessage('The appKey parameter is required');

        $this->gateway->accessToken()->send();
    }

    public function testSecondsToExpireAsStringIsAccepted(): void
    {
        // GP's docs sample returns it as a string
        $body = json_decode(file_get_contents(__DIR__ . '/../Fixtures/token_success.json'), true);
        $body['seconds_to_expire'] = '86399';
        $this->queueResponse(200, json_encode($body));

        $this->assertSame(86399, $this->gateway->accessToken()->send()->getSecondsToExpire());
    }
}
