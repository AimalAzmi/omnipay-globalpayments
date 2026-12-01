<?php

namespace Omnipay\GlobalPayments\Message;

use Omnipay\Common\Exception\InvalidRequestException;

/**
 * Refund a captured sale: POST /transactions/{id}/refund
 *
 * Parameters:
 *   transactionReference — the sale's TRN_ id (PurchaseResponse::getTransactionReference())
 *   amount               — optional; omit to refund the full sale. Partial refunds are allowed.
 *   currency             — used only to convert amount to minor units (GP takes no currency here)
 *   transactionId        — optional reference for the refund itself (8-50 chars, padded like a sale's)
 *
 * Use this once the sale has settled. Before settlement, void() (a reversal) removes the sale
 * from the batch instead.
 */
class RefundRequest extends AbstractRequest
{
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
        if ($this->getTransactionId() !== null && $this->getTransactionId() !== '') {
            $data['reference'] = $this->formatReference((string) $this->getTransactionId());
        }

        return $data;
    }

    public function sendData(mixed $data): RefundResponse
    {
        $path = '/transactions/' . rawurlencode((string) $this->getTransactionReference()) . '/refund';
        $body = $this->sendAuthenticated('POST', $path, fn () => $data);

        return $this->response = new RefundResponse($this, $body, $body['_httpStatus']);
    }
}
