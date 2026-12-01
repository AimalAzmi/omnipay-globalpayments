# omnipay-globalpayments

Omnipay 3 driver for the **Global Payments GP API** (https://developer.globalpayments.com/).
It handles server-to-server card-not-present payments where staff key in the card (MOTO):
sale with automatic capture, refund, and reversal (void).

The official `globalpayments/omnipay-globalpayments` package only covers Heartland, TransIT and
Genius. It does not support GP API, so this driver calls the REST API directly through Omnipay's
HTTP client. It has no dependency on the GP PHP SDK.

## Credentials

Sign in to the developer portal, open your app, and copy its **App ID** and **App Key**.
Sandbox and production use different apps on different hosts:

| | Host |
|---|---|
| Sandbox (`testMode` true) | `https://apis.sandbox.globalpay.com/ucp` |
| Production | `https://apis.globalpay.com/ucp` |

The App Key never goes over the wire. Each access token request is signed with
`SHA-512(nonce . app_key)`. Tokens are cached for the life of the PHP process and renewed
before they expire. If GP rejects a token with a 401, the driver gets a new token and retries once.

## Usage

```php
$gateway = Omnipay::create('GlobalPayments');
$gateway->setAppId($appId);
$gateway->setAppKey($appKey);
$gateway->setCountry('CA');      // the MERCHANT's country, required by GP on every sale
$gateway->setTestMode(true);     // sandbox
// optional: setAccountName('...') if the app has more than one transaction processing account
// optional: setEntryMode('PHONE' | 'MAIL' | 'ECOM'), default MOTO

$response = $gateway->purchase([
    'transactionId' => 123456,          // your reference; padded to GP's 8-char minimum
    'description'   => 'Booking 123456',
    'amount'        => '19.99',         // sent to GP as "1999"
    'currency'      => 'CAD',
    'card'          => [
        'firstName' => 'John', 'lastName' => 'Smith',
        'number' => '4263970000005262', 'expiryMonth' => '05', 'expiryYear' => '39', 'cvv' => '599',
        'address1' => '123 Main St', 'postcode' => 'M5V 2T6',   // sent for AVS when present
    ],
])->send();

$response->isSuccessful();            // HTTP 2xx + action.result_code SUCCESS + status CAPTURED
$response->isDeclined();              // issuer decline (GP returns these as HTTP 200)
$response->isTimeout();               // 504: outcome unknown, reverse it with your reference
$response->getTransactionReference(); // TRN_... — store it for refunds and reversals
$response->getMessage();              // "[ test system ] AUTHORISED", or "<GP error> (CODE 40085)"
$response->getCode();                 // issuer code ("00", "101") or GP's detailed error code

$gateway->refund(['transactionReference' => 'TRN_...', 'amount' => '5.00', 'currency' => 'CAD'])->send();
$gateway->refund(['transactionReference' => 'TRN_...'])->send();   // full refund
$gateway->void(['transactionReference' => 'TRN_...'])->send();     // reversal, before settlement only
$gateway->accessToken()->send()->getAccounts();                    // check credentials
```

The account comes from the token's scope. The driver uses `transaction_processing` if the app
has one, otherwise the first `TRA_` account. Set `accountName` to override this. Sandbox apps come with
`transaction_processing_hpp` and `transaction_processing_dcc` listed first; those are the hosted-page
and currency-conversion accounts, not the ones to use. An `accountName` the app doesn't have fails with
403 `40003` "Access token and merchant info do not match". This error means the account name is wrong,
not that the credentials are.

Failures from GP come back as unsuccessful responses that carry GP's message. This includes
rejected app credentials, which come back as HTTP 403 with code `40004`. Exceptions are thrown
only for invalid input caught before sending (a missing parameter, or a card number that fails
the Luhn check) and for network failures.

## Trying it in the sandbox

```bash
composer install
cp .env.example .env        # fill in GP_APP_ID and GP_APP_KEY

php sandbox.php token                    # check credentials, list accounts
php sandbox.php sale                     # Visa approval
php sandbox.php sale visa-declined       # issuer decline (101)
php sandbox.php sale mc --amount=25.50
php sandbox.php sale amex --dry-run      # show the request body only
php sandbox.php refund TRN_xxx --amount=5.00
php sandbox.php void TRN_xxx
php sandbox.php history                  # last 20 transactions, newest first
php sandbox.php history --days=7 --limit=50
php sandbox.php history TRN_xxx          # one transaction: card, auth code, CVV/AVS results, batch
php sandbox.php all                      # the full set of scenarios, with a pass/fail summary
php sandbox.php cards                    # test card list
```

Set `GP_DEBUG=1` to print each raw response. The script always uses the sandbox host.

Sandbox transactions don't appear in GP's developer portal. `history` reads them from the
reporting API (`GET /transactions` and `GET /transactions/{id}`). Once you're live, transactions also
show in GP's merchant reporting portal. Refunds and reversals each have their own `TRN_` ID and share
the sale's reference; `history TRN_xxx` on a refund shows the sale it came from as `parent`.

## Tests

```bash
vendor/bin/phpunit                                                         # unit tests, mocked HTTP
set -a && . ./.env && set +a && GP_LIVE_TEST=1 vendor/bin/phpunit --group live   # real sandbox calls
```

## Sandbox results (1 December 2026, CAD / CA / MOTO)

Every scenario in `php sandbox.php all` behaved as expected:

- **Approvals:** Visa, Mastercard and Amex sales came back `CAPTURED` with CVV and AVS `MATCHED`.
- **Declines:** issuer codes 101 and 102 came back as HTTP 200 with status `DECLINED`.
- **Refunds:** a 4.00 partial refund and a 6.00 refund of the rest both succeeded. A further 0.01 was
  rejected with `40087`. A full refund with no amount also worked.
- **Reversal:** a same-day reversal came back `REVERSED`.
- **Errors:** a 4-digit Visa CVV was rejected with `40085`, and a wrong app key with `40004`.
- **Communication-error card:** returned HTTP 502, code `50013`. This is reported as a failure, not a decline.
- **Short references:** a 6-digit transaction ID was padded to `00744894` and approved.

## GP API notes

- `X-GP-Version: 2021-03-22` is sent on every request.
- `reference` must be 8–50 characters. `description` is cut at 50.
- Refunds can be partial. GP caps the total refunded at 100% of the sale. Some acquirers allow up to 115%.
- A reversal only works before the batch settles (error `40226` after that). Once the sale has settled, refund it instead.
- `X-GP-Idempotency` is sent when you pass `idempotencyKey`. GP rejects a repeat of the same key within 24 hours with a 409.
