<?php

namespace Omnipay\GlobalPayments\Message;

use Omnipay\Common\Exception\InvalidRequestException;

/**
 * Reverse (void) a transaction before it settles: POST /transactions/{id}/reversal
 *
 * Parameters:
 *   transactionReference — the TRN_ id to reverse. If a sale timed out and you never got an id,
 *                          GP also accepts your own sale reference here.
 *   amount               — optional; omit to reverse in full (partial reversal is not enabled in sandbox)
 *   currency             — used only to convert amount to minor units
 *   reversalReason       — optional: CUSTOMER_CANCELLATION, MISTAKE, DUPLICATE, OTHER, ...
 *
 * Settled transactions cannot be reversed (400 INVALID_TRANSACTION_ACTION 40226); refund them instead.
 */
class VoidRequest extends AbstractRequest
{
    public function getReversalReason(): ?string
    {
        return $this->getParameter('reversalReason');
    }

    public function setReversalReason(?string $value): static
    {
        return $this->setParameter('reversalReason', $value);
    }

    /**
     * @throws InvalidRequestException
     */
    public function getData(): array
    {
        $this->validate('transactionReference');

        $data = [];

        if ($this->getAmount() !== null) {
            $data['amount'] = (string) $this->getAmountInteger();
        }
        if ($this->getReversalReason()) {
            $data['reversal_reason'] = strtoupper($this->getReversalReason());
        }

        return $data;
    }

    public function sendData(mixed $data): VoidResponse
    {
        $path = '/transactions/' . rawurlencode((string) $this->getTransactionReference()) . '/reversal';
        $body = $this->sendAuthenticated('POST', $path, fn () => $data);

        return $this->response = new VoidResponse($this, $body, $body['_httpStatus']);
    }
}
