<?php

namespace GlobalPayments\Api\Entities\WpAccess;

use GlobalPayments\Api\Builders\WpAccessCaptureBuilder;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Transaction;

class WpAccessTransaction extends Transaction
{
    public ?string $commandId = null;
    public ?array $links = null;
    public ?int $httpStatusCode = null;

    public static function fromQuerySummary(WpAccessTransactionSummary $summary): self
    {
        $transaction = new self();
        $transaction->transactionId = $summary->transactionId;
        $transaction->clientTransactionId = $summary->clientTransactionId;
        $transaction->links = $summary->links;
        $transaction->amount = $summary->amount;
        $transaction->currency = $summary->currency;
        return $transaction;
    }

    public function capture($amount = null)
    {
        if ($amount !== null) {
            throw new ArgumentException('Full WP Access capture does not accept an amount.');
        }
        return new WpAccessCaptureBuilder(WpAccessCaptureBuilder::FULL, $this->links);
    }

    public function partialCapture($amount): WpAccessCaptureBuilder
    {
        if (!is_int($amount) || $amount <= 0) {
            throw new ArgumentException('Partial capture amount must be a positive integer in minor units.');
        }
        return new WpAccessCaptureBuilder(WpAccessCaptureBuilder::PARTIAL, $this->links, $amount);
    }
}
