<?php

namespace Omnipay\GlobalPayments\Message;

use Omnipay\Common\Exception\InvalidRequestException;

/**
 * Card-not-present SALE with automatic capture: POST /transactions
 *
 * Omnipay parameters:
 *   transactionId — your reference (shown in GP's portal). Padded to GP's 8-char minimum, cut at 50.
 *   amount        — e.g. "19.99"; sent to GP in minor units ("1999")
 *   currency      — ISO 4217, e.g. "CAD"
 *   country       — the MERCHANT's country (ISO 3166 alpha-2), e.g. "CA". Not the cardholder's.
 *   card          — firstName, lastName, number, expiryMonth, expiryYear, cvv; address1 and
 *                   postcode are sent for AVS when present
 *   description   — optional, cut at 50 chars
 *   entryMode     — MOTO (default: staff keyed the card from a phone call), PHONE, MAIL or ECOM
 *   accountName   — optional; defaults to the app's transaction processing account
 */
class PurchaseRequest extends AbstractRequest
{
    public function getCountry(): ?string
    {
        return $this->getParameter('country');
    }

    public function setCountry(?string $value): static
    {
        return $this->setParameter('country', $value);
    }

    public function getEntryMode(): string
    {
        return $this->getParameter('entryMode') ?: 'MOTO';
    }

    public function setEntryMode(?string $value): static
    {
        return $this->setParameter('entryMode', $value);
    }

    /**
     * @throws InvalidRequestException
     */
    public function getData(): array
    {
        $this->validate('transactionId', 'amount', 'currency', 'card');
        $this->requireNonEmpty('country');

        $card = $this->getCard();
        $card->validate();

        $cvv = trim((string) $card->getCvv());

        $data = [
            'account_name' => $this->getAccountName() ?: null,
            'channel'      => 'CNP',
            'type'         => 'SALE',
            'capture_mode' => 'AUTO',
            'amount'       => (string) $this->getAmountInteger(),
            'currency'     => strtoupper($this->getCurrency()),
            'reference'    => $this->formatReference((string) $this->getTransactionId()),
            'country'      => strtoupper($this->getCountry()),
            'description'  => $this->getDescription() ? substr($this->getDescription(), 0, 50) : null,
            'payment_method' => [
                'name'       => trim($card->getFirstName() . ' ' . $card->getLastName()) ?: null,
                'entry_mode' => strtoupper($this->getEntryMode()),
                'card'       => [
                    'number'          => $card->getNumber(),
                    'expiry_month'    => str_pad((string) $card->getExpiryMonth(), 2, '0', STR_PAD_LEFT),
                    'expiry_year'     => substr((string) $card->getExpiryYear(), -2),
                    'cvv'             => $cvv !== '' ? $cvv : null,
                    'cvv_indicator'   => $cvv !== '' ? 'PRESENT' : 'NOT_PRESENT',
                    'avs_address'     => $this->limit($card->getBillingAddress1(), 50),
                    'avs_postal_code' => $this->limit($card->getBillingPostcode(), 50),
                ],
            ],
        ];

        return self::withoutEmpty($data);
    }

    /**
     * @throws \Omnipay\Common\Exception\InvalidRequestException
     */
    public function sendData(mixed $data): PurchaseResponse
    {
        $body = $this->sendAuthenticated('POST', '/transactions', function (array $session) use ($data) {
            // The account is only known once we have a token; GP requires one of the two.
            if (empty($data['account_name'])) {
                if ($session['account_name']) {
                    $data = ['account_name' => $session['account_name']] + $data;
                } elseif ($session['account_id']) {
                    $data = ['account_id' => $session['account_id']] + $data;
                }
            }

            return $data;
        });

        return $this->response = new PurchaseResponse($this, $body, $body['_httpStatus']);
    }

    private function limit(?string $value, int $length): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : substr($value, 0, $length);
    }

    /**
     * Drop nulls and empty strings, which GP rejects as "contains unexpected data".
     */
    private static function withoutEmpty(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::withoutEmpty($value);
            } elseif ($value === null || $value === '') {
                unset($data[$key]);
            }
        }

        return $data;
    }
}
