<?php

namespace Omnipay\GlobalPayments\Message;

use Omnipay\Common\Message\AbstractResponse;
use Omnipay\Common\Message\RequestInterface;

/**
 * GP API transaction response.
 *
 * Approved: HTTP 2xx, action.result_code SUCCESS and a status in successStatuses().
 * Declined: HTTP 200 (not an error!), action.result_code DECLINED, status DECLINED,
 *           payment_method.result holds the issuer code (101, 102, ...).
 * Error:    HTTP 4xx/5xx with error_code, detailed_error_code and detailed_error_description.
 */
class Response extends AbstractResponse
{
    public function __construct(RequestInterface $request, array $data, protected int $statusCode = 200)
    {
        unset($data['_httpStatus']);
        parent::__construct($request, $data);
    }

    /**
     * Statuses that count as approved for this operation.
     *
     * @return string[]
     */
    protected function successStatuses(): array
    {
        return ['CAPTURED'];
    }

    public function isSuccessful(): bool
    {
        return $this->statusCode >= 200 && $this->statusCode < 300
            && $this->getResultCode() === 'SUCCESS'
            && in_array($this->getStatus(), $this->successStatuses(), true);
    }

    public function isRedirect(): bool
    {
        return false;
    }

    /**
     * The issuer said no (as opposed to a request or system error).
     */
    public function isDeclined(): bool
    {
        return $this->getStatus() === 'DECLINED' || $this->getResultCode() === 'DECLINED';
    }

    /**
     * GP timed out talking to the processor: the payment may or may not have gone through.
     * GP's guidance is to reverse it using your reference.
     */
    public function isTimeout(): bool
    {
        return $this->statusCode === 504 || ($this->data['error_code'] ?? null) === 'TIMEOUT_DOWNSTREAM';
    }

    /**
     * The GP transaction ID (TRN_...). Store it: refunds and reversals are made against it.
     */
    public function getTransactionReference(): ?string
    {
        return $this->data['id'] ?? null;
    }

    /**
     * Our reference, as GP recorded it.
     */
    public function getTransactionId(): ?string
    {
        return $this->data['reference'] ?? null;
    }

    /** CAPTURED, DECLINED, REVERSED, ... */
    public function getStatus(): ?string
    {
        return $this->data['status'] ?? null;
    }

    /** SUCCESS or DECLINED. */
    public function getResultCode(): ?string
    {
        return $this->data['action']['result_code'] ?? null;
    }

    /**
     * Issuer response code (00 approved, 101 declined, ...) or, on an error, GP's detailed error code.
     */
    public function getCode(): ?string
    {
        $code = $this->data['payment_method']['result'] ?? $this->data['detailed_error_code'] ?? null;

        return $code === null || $code === '' ? null : (string) $code;
    }

    public function getMessage(): ?string
    {
        if ($this->isError()) {
            return AbstractRequest::describeError($this->data + ['_httpStatus' => $this->statusCode]);
        }

        $message = $this->data['payment_method']['message'] ?? null;

        return $message !== null && $message !== '' ? $message : $this->getStatus();
    }

    public function getAuthorizationCode(): ?string
    {
        return ($this->data['payment_method']['card']['authcode'] ?? '') ?: null;
    }

    public function getErrorCode(): ?string
    {
        return $this->data['error_code'] ?? null;
    }

    public function getDetailedErrorCode(): ?string
    {
        return isset($this->data['detailed_error_code']) ? (string) $this->data['detailed_error_code'] : null;
    }

    public function getHttpStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * Request rejected or failed (not a decline): non-2xx, or a body with no transaction in it.
     */
    protected function isError(): bool
    {
        return $this->statusCode < 200 || $this->statusCode >= 300
            || isset($this->data['error_code'])
            || !isset($this->data['id']);
    }
}
