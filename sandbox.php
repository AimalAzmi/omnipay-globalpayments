<?php

/**
 * Try individual transactions against the GP API sandbox.
 *
 *   php sandbox.php token                         check the app credentials, list its accounts
 *   php sandbox.php sale [card] [--amount=12.34]  run one sale (default card: visa)
 *   php sandbox.php sale [card] --dry-run         print the request body, send nothing
 *   php sandbox.php refund TRN_xxx [--amount=..]  refund a sale (omit amount for a full refund)
 *   php sandbox.php void TRN_xxx                  reverse a sale
 *   php sandbox.php history [--days=N]            recent transactions, newest first (--limit=20 by default;
 *                                                 without --days, GP returns those since the 1st of last month)
 *   php sandbox.php history TRN_xxx               one transaction in detail (CVV/AVS results, batch, parent sale)
 *   php sandbox.php all                           approvals, declines, refunds, reversal and errors in one go
 *   php sandbox.php cards                         list the test cards
 *
 * Reads GP_APP_ID, GP_APP_KEY (and optionally GP_ACCOUNT_NAME, GP_CURRENCY, GP_COUNTRY)
 * from ./.env or the environment. Always uses the sandbox host.
 */

require __DIR__ . '/vendor/autoload.php';

use Omnipay\GlobalPayments\Gateway;
use Omnipay\GlobalPayments\Message\AccessTokenResponse;
use Omnipay\GlobalPayments\Message\Response;
use Omnipay\Omnipay;

// GP sandbox test cards (developer.globalpayments.com/resources/test-cards). Any future expiry works.
const CARDS = [
    'visa'          => ['4263970000005262', '599',  'approved'],
    'mc'            => ['5425230000004415', '599',  'approved'],
    'amex'          => ['374101000000608',  '1234', 'approved'],
    'visa-declined' => ['4000120000001154', '599',  'declined, issuer code 101'],
    'mc-declined'   => ['5114610000004778', '599',  'declined, issuer code 101'],
    'amex-declined' => ['376525000000010',  '1234', 'declined, issuer code 101'],
    'visa-referral' => ['4000130000001724', '599',  'declined, issuer code 102 (referral)'],
    'visa-lost'     => ['4000160000004147', '599',  'declined, issuer code 103 (lost/stolen)'],
    'visa-comms'    => ['4009830000001985', '599',  'communication error (HTTP 502), not a decline'],
];

loadEnv(__DIR__ . '/.env');

$args    = array_slice($argv, 1);
$command = $args[0] ?? 'help';
$options = [];
$params  = [];
foreach (array_slice($args, 1) as $arg) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $arg, $m)) {
        $options[$m[1]] = $m[2] ?? true;
    } else {
        $params[] = $arg;
    }
}

$currency = getenv('GP_CURRENCY') ?: 'CAD';

if ($command === 'cards') {
    foreach (CARDS as $name => [$number, $cvv, $result]) {
        printf("  %-14s %-17s cvv %-5s %s\n", $name, $number, $cvv, $result);
    }
    exit(0);
}

if (!in_array($command, ['token', 'sale', 'refund', 'void', 'history', 'all'], true)) {
    echo preg_replace('/^ \* ?/m', '', explode('*/', explode('/**', file_get_contents(__FILE__), 2)[1], 2)[0]);
    exit($command === 'help' ? 0 : 1);
}

$gateway = makeGateway();

if (!getenv('GP_APP_ID') || !getenv('GP_APP_KEY')) {
    if ($command === 'sale' && isset($options['dry-run'])) {
        $gateway->setAppId('dry-run')->setAppKey('dry-run');
    } else {
        fail("Set GP_APP_ID and GP_APP_KEY in .env (copy .env.example).");
    }
}

switch ($command) {
    case 'token':
        showToken($gateway->accessToken()->send());
        break;

    case 'sale':
        $request = $gateway->purchase(saleParams($params[0] ?? 'visa', $options['amount'] ?? '10.00', $currency));
        if (isset($options['dry-run'])) {
            echo "POST " . $request->getEndpoint() . "/transactions\n";
            echo json_encode(maskCard($request->getData()), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
            break;
        }
        show('Sale', $request->send());
        break;

    case 'refund':
        $id = $params[0] ?? fail('Usage: php sandbox.php refund TRN_xxx [--amount=1.00]');
        show('Refund', $gateway->refund(array_filter([
            'transactionReference' => $id,
            'amount'               => $options['amount'] ?? null,
            'currency'             => $currency,
        ]))->send());
        break;

    case 'void':
        $id = $params[0] ?? fail('Usage: php sandbox.php void TRN_xxx');
        show('Reversal', $gateway->void(['transactionReference' => $id])->send());
        break;

    case 'history':
        history($gateway, $params[0] ?? null, $options);
        break;

    case 'all':
        runAll($gateway, $currency);
        break;
}

/**
 * Sandbox transactions are not shown in GP's portal, only through the reporting API:
 * GET /transactions (list) and GET /transactions/{id} (one).
 */
function history(Gateway $gateway, ?string $id, array $options): void
{
    $token = $gateway->accessToken()->send();
    if (!$token->isSuccessful()) {
        showToken($token);
        exit(1);
    }

    if ($id !== null) {
        showTransaction(reportingGet($gateway, $token->getToken(), '/transactions/' . rawurlencode($id)));
        return;
    }

    $query = [
        'page'      => 1,
        'page_size' => max(1, min(100, (int) ($options['limit'] ?? 20))),
        'order_by'  => 'TIME_CREATED',
        'order'     => 'DESC',
    ];
    if (isset($options['days'])) {
        $query['from_time_created'] = gmdate('Y-m-d', strtotime('-' . max(0, (int) $options['days']) . ' days'));
    }

    $body = reportingGet($gateway, $token->getToken(), '/transactions?' . http_build_query($query));

    $rows = $body['transactions'] ?? [];
    printf(
        "%d of %d transactions, %s to %s (UTC), newest first\n\n",
        count($rows),
        $body['total_record_count'] ?? count($rows),
        substr($body['filter']['from_time_created'] ?? '?', 0, 10),
        substr($body['filter']['to_time_created'] ?? '?', 0, 10)
    );
    $lines = array_map(function (array $t) {
        $card = $t['payment_method']['card'] ?? [];

        return [
            str_replace('T', ' ', substr($t['time_created'] ?? '', 0, 19)),
            $t['type'] ?? '',
            $t['status'] ?? '',
            minorToDecimal($t['amount'] ?? ''),
            $t['currency'] ?? '',
            trim(($card['brand'] ?? '') . ' ' . substr($card['masked_number_first6last4'] ?? '', -4)),
            $t['reference'] ?? '',
            $t['id'] ?? '',
        ];
    }, $rows);
    $width = fn (int $col) => max(array_map(fn ($line) => strlen($line[$col]), $lines ?: [array_fill(0, 8, '')]));
    $format = "%-19s  %-{$width(1)}s  %-{$width(2)}s  %{$width(3)}s %-3s  %-{$width(5)}s  %-{$width(6)}s  %s\n";
    foreach ($lines as $line) {
        printf($format, ...$line);
    }
    if (!$rows) {
        echo "  (none; widen the window with --days=60)\n";
    }
}

/**
 * GET from the reporting API. Prints GP's error and exits on failure.
 */
function reportingGet(Gateway $gateway, string $token, string $path): array
{
    $response = (new \Omnipay\Common\Http\Client())->request('GET', $gateway->getEndpoint() . $path, [
        'Authorization' => 'Bearer ' . $token,
        'Accept'        => 'application/json',
        'X-GP-Version'  => $gateway->getApiVersion(),
    ]);

    $body = json_decode((string) $response->getBody(), true);
    $body = is_array($body) ? $body : [];
    $body['_httpStatus'] = $response->getStatusCode();

    if (getenv('GP_DEBUG')) {
        echo json_encode($body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }
    if ($response->getStatusCode() >= 300) {
        fail("  FAILED: " . \Omnipay\GlobalPayments\Message\AbstractRequest::describeError($body));
    }

    return $body;
}

function showTransaction(array $t): void
{
    $method = $t['payment_method'] ?? [];
    $card   = $method['card'] ?? [];

    echo "--- {$t['id']} " . str_repeat('-', max(0, 55 - strlen($t['id'] ?? ''))) . "\n";
    $rows = [
        'created'     => $t['time_created'] ?? null,
        'type'        => $t['type'] ?? null,
        'status'      => $t['status'] ?? null,
        'amount'      => trim(minorToDecimal($t['amount'] ?? '') . ' ' . ($t['currency'] ?? '')),
        'reference'   => $t['reference'] ?? null,
        'description' => $t['description'] ?? null,
        'result'      => trim(($method['result'] ?? '') . ' ' . ($method['message'] ?? '')),
        'entry mode'  => $method['entry_mode'] ?? null,
        'card'        => trim(($card['brand'] ?? '') . ' ' . ($card['funding'] ?? '') . ' ' . ($card['masked_number_first6last4'] ?? '')),
        'auth code'   => $card['authcode'] ?? null,
        'cvv'         => $card['cvv_result'] ?? null,
        'avs address' => $card['avs_address_result'] ?? null,
        'avs postal'  => $card['avs_postal_code_result'] ?? null,
        'account'     => $t['account_name'] ?? null,
        'batch'       => $t['batch_id'] ?? null,
        'parent'      => ($t['parent_resource_id'] ?? '') !== ($t['id'] ?? '') ? ($t['parent_resource_id'] ?? null) : null,
    ];
    foreach ($rows as $key => $value) {
        if ($value !== null && $value !== '' && $value !== '-') {
            printf("  %-11s %s\n", $key, $value);
        }
    }
}

/**
 * "2550" -> "25.50". GP amounts are in minor units; every currency this script uses has two decimals.
 */
function minorToDecimal(string $amount): string
{
    return $amount === '' ? '-' : number_format((int) $amount / 100, 2, '.', '');
}

function runAll(Gateway $gateway, string $currency): void
{
    $results = [];
    $check = function (string $label, bool $ok, $response = null) use (&$results) {
        $results[] = [$label, $ok];
        if ($response) {
            show($label, $response);
        }
        echo ($ok ? "  ✔ as expected" : "  ✘ NOT as expected") . "\n\n";
    };

    $token = $gateway->accessToken()->send();
    showToken($token);
    $check('Access token', $token->isSuccessful());
    if (!$token->isSuccessful()) {
        return;
    }

    foreach (['visa', 'mc', 'amex'] as $card) {
        $sale = $gateway->purchase(saleParams($card, '10.00', $currency))->send();
        $check("Sale approved ($card)", $sale->isSuccessful() && $sale->getStatus() === 'CAPTURED', $sale);
        $sales[$card] = $sale;
    }

    foreach (['visa-declined', 'mc-declined', 'visa-referral'] as $card) {
        $sale = $gateway->purchase(saleParams($card, '10.00', $currency))->send();
        $check("Sale declined ($card)", !$sale->isSuccessful() && $sale->isDeclined(), $sale);
    }

    $saleId = $sales['visa']->getTransactionReference();
    if ($saleId) {
        $partial = $gateway->refund(['transactionReference' => $saleId, 'amount' => '4.00', 'currency' => $currency])->send();
        $check('Partial refund 4.00 of 10.00', $partial->isSuccessful(), $partial);

        $rest = $gateway->refund(['transactionReference' => $saleId, 'amount' => '6.00', 'currency' => $currency])->send();
        $check('Refund remaining 6.00', $rest->isSuccessful(), $rest);

        $over = $gateway->refund(['transactionReference' => $saleId, 'amount' => '0.01', 'currency' => $currency])->send();
        $check('Over-refund rejected (GP may allow up to 115%)', !$over->isSuccessful(), $over);
    }

    $mcId = $sales['mc']->getTransactionReference();
    if ($mcId) {
        $void = $gateway->void(['transactionReference' => $mcId])->send();
        $check('Reverse the Mastercard sale', $void->isSuccessful() && $void->getStatus() === 'REVERSED', $void);
    }

    $amexId = $sales['amex']->getTransactionReference();
    if ($amexId) {
        $full = $gateway->refund(['transactionReference' => $amexId])->send();
        $check('Full refund (no amount) of the Amex sale', $full->isSuccessful(), $full);
    }

    $badCvv = $gateway->purchase(saleParams('visa', '10.00', $currency, ['cvv' => '1234']))->send();
    $check('4-digit CVV on Visa rejected', !$badCvv->isSuccessful() && !$badCvv->isDeclined(), $badCvv);

    $bad = makeGateway()->setAppKey('definitely-wrong');
    $wrong = $bad->purchase(saleParams('visa', '10.00', $currency))->send();
    $check('Wrong app key reported, not thrown', !$wrong->isSuccessful() && $wrong->getHttpStatusCode() === 403, $wrong);

    $passed = count(array_filter($results, fn ($r) => $r[1]));
    echo str_repeat('=', 60) . "\n";
    foreach ($results as [$label, $ok]) {
        echo ($ok ? '✔ ' : '✘ ') . $label . "\n";
    }
    echo "\n{$passed}/" . count($results) . " scenarios behaved as expected.\n";
}

function makeGateway(): Gateway
{
    /** @var Gateway $gateway */
    $gateway = Omnipay::create('GlobalPayments');
    $gateway->setTestMode(true);
    $gateway->setAppId(getenv('GP_APP_ID') ?: '');
    $gateway->setAppKey(getenv('GP_APP_KEY') ?: '');
    $gateway->setAccountName(getenv('GP_ACCOUNT_NAME') ?: '');
    $gateway->setCountry(getenv('GP_COUNTRY') ?: 'CA');

    if ($url = getenv('GP_BASE_URL')) {
        if (!str_contains($url, 'sandbox')) {
            fail("Refusing to run against {$url}: this script is for the sandbox only.");
        }
        $gateway->setBaseUrl($url);
    }

    return $gateway;
}

/**
 * The same parameter shape hapi's TransactionController builds.
 */
function saleParams(string $cardName, string $amount, string $currency, array $cardOverrides = []): array
{
    if (!isset(CARDS[$cardName])) {
        fail("Unknown card '{$cardName}'. Run: php sandbox.php cards");
    }
    [$number, $cvv] = CARDS[$cardName];

    $reference = (string) random_int(10000000, 99999999);

    return [
        'transactionId' => $reference,
        'description'   => "{$reference}JSmith" . date('dmy') . 'Toronto',
        'amount'        => $amount,
        'currency'      => $currency,
        'card'          => $cardOverrides + [
            'firstName'   => 'John',
            'lastName'    => 'Smith',
            'number'      => $number,
            'expiryMonth' => '05',
            'expiryYear'  => '39',
            'cvv'         => $cvv,
            'address1'    => '123 Main St',
            'city'        => 'Toronto',
            'postcode'    => 'M5V 2T6',
            'state'       => 'ON',
            'country'     => 'CA',
        ],
    ];
}

function show(string $label, Response $response): void
{
    echo "--- {$label} " . str_repeat('-', max(0, 55 - strlen($label))) . "\n";
    $rows = [
        'successful'  => $response->isSuccessful() ? 'YES' : 'no',
        'declined'    => $response->isDeclined() ? 'yes' : 'no',
        'http'        => $response->getHttpStatusCode(),
        'status'      => $response->getStatus(),
        'code'        => $response->getCode(),
        'message'     => $response->getMessage(),
        'gp id'       => $response->getTransactionReference(),
        'reference'   => $response->getTransactionId(),
        'auth code'   => $response->getAuthorizationCode(),
        'amount'      => $response->getData()['amount'] ?? null,
    ];
    foreach ($rows as $key => $value) {
        if ($value !== null && $value !== '') {
            printf("  %-11s %s\n", $key, $value);
        }
    }
    if (getenv('GP_DEBUG')) {
        echo json_encode($response->getData(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }
}

function showToken(AccessTokenResponse $response): void
{
    echo "--- Access token " . str_repeat('-', 43) . "\n";
    if (!$response->isSuccessful()) {
        echo "  FAILED: " . $response->getMessage() . "\n";
        return;
    }
    echo "  merchant    " . $response->getMerchantId() . "\n";
    echo "  expires in  " . $response->getSecondsToExpire() . "s\n";
    foreach ($response->getAccounts() as $account) {
        printf("  account     %-20s %s\n", $account['name'] ?? '', $account['id'] ?? '');
    }
}

function maskCard(array $data): array
{
    $card = &$data['payment_method']['card'];
    $card['number'] = substr($card['number'], 0, 6) . str_repeat('*', strlen($card['number']) - 10) . substr($card['number'], -4);
    if (isset($card['cvv'])) {
        $card['cvv'] = '***';
    }

    return $data;
}

function loadEnv(string $file): void
{
    if (!is_file($file)) {
        return;
    }
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (preg_match('/^\s*([A-Z_][A-Z0-9_]*)\s*=\s*(.*?)\s*$/', $line, $m) && getenv($m[1]) === false) {
            putenv($m[1] . '=' . trim($m[2], "\"'"));
        }
    }
}

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}
