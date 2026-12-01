<?php

namespace Omnipay\GlobalPayments\Message;

use Omnipay\Common\Exception\InvalidRequestException;
use Omnipay\Common\Message\AbstractRequest as OmnipayAbstractRequest;
use Omnipay\GlobalPayments\Gateway;

/**
 * Shared GP API plumbing: endpoint selection, access tokens and the JSON request helper.
 *
 * Every transaction call needs a bearer token from POST /accesstoken. Tokens are cached per
 * host + app for the life of the PHP process (so a queue worker reuses them) and refreshed
 * a minute before they expire, or straight away if the gateway rejects one as invalid.
 */
abstract class AbstractRequest extends OmnipayAbstractRequest
{
    /** Ask for tokens that last an hour; the cache refreshes early anyway. */
    const TOKEN_LIFETIME = 3600;

    /** Refresh this many seconds before the gateway says the token expires. */
    const TOKEN_EXPIRY_MARGIN = 60;

    /** @var array<string, array{token: string, expires: int, account_id: ?string, account_name: ?string}> */
    private static array $tokenCache = [];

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
        return $this->getParameter('apiVersion') ?: '2021-03-22';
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
     * A token obtained elsewhere. When set, no /accesstoken call is made.
     */
    public function getAccessToken(): ?string
    {
        return $this->getParameter('accessToken');
    }

    public function setAccessToken(?string $value): static
    {
        return $this->setParameter('accessToken', $value);
    }

    /**
     * Sent as X-GP-Idempotency. GP rejects a repeat of the same key within 24 hours with 409,
     * which makes a retried request safe.
     */
    public function getIdempotencyKey(): ?string
    {
        return $this->getParameter('idempotencyKey');
    }

    public function setIdempotencyKey(?string $value): static
    {
        return $this->setParameter('idempotencyKey', $value);
    }

    public function getEndpoint(): string
    {
        return rtrim($this->getBaseUrl() ?: ($this->getTestMode() ? Gateway::SANDBOX_URL : Gateway::PRODUCTION_URL), '/');
    }

    public static function clearTokenCache(): void
    {
        self::$tokenCache = [];
    }

    /**
     * Like validate(), but an empty string also counts as missing (the gateway defaults are '').
     *
     * @throws InvalidRequestException
     */
    protected function requireNonEmpty(string ...$keys): void
    {
        foreach ($keys as $key) {
            if (trim((string) $this->getParameter($key)) === '') {
                throw new InvalidRequestException("The $key parameter is required");
            }
        }
    }

    /**
     * POST /accesstoken. secret = lowercase hex SHA-512 of nonce . app_key; the app key itself is never sent.
     *
     * @return array decoded body plus _httpStatus
     */
    protected function requestAccessToken(): array
    {
        $nonce = $this->generateNonce();

        $data = [
            'app_id'            => $this->getAppId(),
            'nonce'             => $nonce,
            'secret'            => hash('sha512', $nonce . $this->getAppKey()),
            'grant_type'        => 'client_credentials',
            'seconds_to_expire' => self::TOKEN_LIFETIME,
        ];

        return $this->sendJson('POST', '/accesstoken', $data, false);
    }

    /**
     * The cached token for this host and app, fetching one if needed.
     *
     * @throws InvalidRequestException when appId or appKey is missing
     * @throws AccessTokenFailed when the gateway refuses to issue a token
     * @return array{token: string, expires: int, account_id: ?string, account_name: ?string}
     */
    protected function getSession(bool $forceRefresh = false): array
    {
        if ($token = $this->getAccessToken()) {
            return ['token' => $token, 'expires' => PHP_INT_MAX, 'account_id' => null, 'account_name' => null];
        }

        $this->requireNonEmpty('appId', 'appKey');

        $key = $this->getEndpoint() . '|' . $this->getAppId() . '|' . hash('sha256', $this->getAppKey());

        if (!$forceRefresh && isset(self::$tokenCache[$key]) && self::$tokenCache[$key]['expires'] > time()) {
            return self::$tokenCache[$key];
        }

        unset(self::$tokenCache[$key]);
        $body = $this->requestAccessToken();

        if (empty($body['token'])) {
            throw new AccessTokenFailed($body);
        }

        $lifetime = (int) ($body['seconds_to_expire'] ?? self::TOKEN_LIFETIME);
        $account  = $this->pickAccount($body['scope']['accounts'] ?? []);

        return self::$tokenCache[$key] = [
            'token'        => (string) $body['token'],
            'expires'      => time() + max(0, $lifetime - self::TOKEN_EXPIRY_MARGIN),
            'account_id'   => $account['id'] ?? null,
            'account_name' => $account['name'] ?? null,
        ];
    }

    /**
     * The account named by accountName; else the one called "transaction_processing"; else the
     * first transaction processing (TRA_) account. Apps can have several TRA_ accounts, e.g.
     * transaction_processing_hpp (hosted page) and transaction_processing_dcc listed first.
     */
    protected function pickAccount(array $accounts): ?array
    {
        $wanted = $this->getAccountName() ?: 'transaction_processing';

        foreach ($accounts as $account) {
            if (strcasecmp($account['name'] ?? '', $wanted) === 0) {
                return $account;
            }
        }

        if ($this->getAccountName() !== '') {
            // Not in this app's scope: send it anyway and let GP say no (403, 40003).
            return ['id' => null, 'name' => $wanted];
        }

        foreach ($accounts as $account) {
            if (str_starts_with((string) ($account['id'] ?? ''), 'TRA_')) {
                return $account;
            }
        }

        return null;
    }

    /**
     * The account_name to send: accountName if set, else the one picked from the token scope.
     */
    protected function resolveAccountName(array $session): ?string
    {
        return $this->getAccountName() ?: $session['account_name'];
    }

    /**
     * Send an authenticated request. A 401 means the cached token was revoked or expired early,
     * so get a new one and try once more. If no token can be had, the token error body is returned
     * so the caller gets an ordinary failed response with GP's reason.
     *
     * @param callable(array $session): array $buildBody builds the body once the session (and so the account) is known
     */
    protected function sendAuthenticated(string $method, string $path, callable $buildBody): array
    {
        try {
            $session = $this->getSession();
            $body    = $this->sendJson($method, $path, $buildBody($session), true, $session['token']);

            if ($body['_httpStatus'] === 401 && !$this->getAccessToken()) {
                $session = $this->getSession(true);
                $body    = $this->sendJson($method, $path, $buildBody($session), true, $session['token']);
            }
        } catch (AccessTokenFailed $e) {
            return $e->body;
        }

        return $body;
    }

    /**
     * JSON request to the GP API. HTTP errors carry a JSON error body, so they must not throw.
     */
    protected function sendJson(string $method, string $path, array $data, bool $idempotent = true, ?string $token = null): array
    {
        $headers = [
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
            'X-GP-Version' => $this->getApiVersion(),
        ];

        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        if ($idempotent && $this->getIdempotencyKey()) {
            $headers['X-GP-Idempotency'] = $this->getIdempotencyKey();
        }

        $httpResponse = $this->httpClient->request(
            $method,
            $this->getEndpoint() . $path,
            $headers,
            json_encode($data ?: new \stdClass(), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
        );

        $body = json_decode((string) $httpResponse->getBody(), true);
        $body = is_array($body) ? $body : [];
        $body['_httpStatus'] = $httpResponse->getStatusCode();

        return $body;
    }

    /**
     * Unique per token request. GP's docs use a UTC timestamp with milliseconds, e.g. 2029-03-14T13:24:10.832Z.
     */
    protected function generateNonce(): string
    {
        $now = \DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', microtime(true)));

        return $now->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * "Credentials not recognized to create access token. (ACTION_NOT_AUTHORIZED 40004)"
     */
    public static function describeError(array $body): string
    {
        $description = trim((string) ($body['detailed_error_description'] ?? ''));
        $codes       = trim(($body['error_code'] ?? '') . ' ' . ($body['detailed_error_code'] ?? ''));

        if ($description === '' && $codes === '') {
            return 'HTTP ' . ($body['_httpStatus'] ?? '?') . ' from gateway';
        }

        return trim($description . ($codes !== '' ? " ({$codes})" : ''));
    }

    /**
     * GP references are 8-50 chars. Keep the characters GP shows cleanly and left-pad short IDs with zeros.
     */
    protected function formatReference(string $value): string
    {
        $value = substr(preg_replace('/[^A-Za-z0-9_\-.]/', '-', $value), 0, 50);

        return str_pad($value, 8, '0', STR_PAD_LEFT);
    }
}
