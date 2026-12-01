<?php

namespace Omnipay\GlobalPayments\Message;

/**
 * Reversal response: approved when status is REVERSED.
 */
class VoidResponse extends Response
{
    protected function successStatuses(): array
    {
        return ['REVERSED'];
    }
}
