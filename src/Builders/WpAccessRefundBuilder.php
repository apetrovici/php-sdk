<?php

namespace GlobalPayments\Api\Builders;

use GlobalPayments\Api\Entities\Enums\TransactionModifier;
use GlobalPayments\Api\Entities\Enums\TransactionType;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Gateways\IAccessRequestGateway;
use GlobalPayments\Api\ServicesContainer;

class WpAccessRefundBuilder extends ManagementBuilder
{
    public const FULL = 'full';
    public const PARTIAL = 'partial';

    private string $operation;
    private ?int $minorAmount;
    private ?string $actionLink;

    public function __construct(string $operation, ?array $links, $amount = null)
    {
        parent::__construct(TransactionType::REFUND);
        if (!in_array($operation, [self::FULL, self::PARTIAL], true)) {
            throw new ArgumentException('Unsupported WP Access refund operation.');
        }
        if ($operation === self::FULL && $amount !== null) {
            throw new ArgumentException('Full WP Access refund does not accept an amount.');
        }
        if ($operation === self::PARTIAL && (!is_int($amount) || $amount <= 0)) {
            throw new ArgumentException('Partial refund amount must be a positive integer in minor units.');
        }

        $relation = $operation === self::FULL ? 'cardPayments:refund' : 'cardPayments:partialRefund';
        $href = $links[$relation]['href'] ?? null;
        $this->operation = $operation;
        $this->minorAmount = $amount;
        $this->actionLink = is_string($href) ? $href : null;
    }

    protected function setupValidations()
    {
    }

    public function withAmount($amount)
    {
        if ($amount !== null) {
            throw new ArgumentException('Set a partial amount only through partialRefund().');
        }
        return $this;
    }

    public function withMultiCapture($sequence = 1, $paymentCount = 1): ManagementBuilder
    {
        throw new UnsupportedTransactionException('WP Access refund does not support sequence inputs.');
    }

    public function withIdempotencyKey($value)
    {
        throw new UnsupportedTransactionException('WP Access refund does not support idempotency keys.');
    }

    public function execute($configName = 'default')
    {
        $this->validateRefund();
        $client = ServicesContainer::instance()->getClient($configName);
        if (!$client instanceof IAccessRequestGateway) {
            throw new UnsupportedTransactionException('The configured gateway does not support WP Access refund.');
        }
        return $client->processBuilderRequest($this);
    }

    public function validateRefund(): void
    {
        if ($this->transactionType !== TransactionType::REFUND ||
            $this->transactionModifier !== TransactionModifier::NONE) {
            throw new ArgumentException('The WP Access refund operation cannot be changed.');
        }
        $allowed = [
            'transactionType', 'transactionModifier', 'currency', 'reference', 'supplementaryData',
            'validations', 'executed', 'operation', 'minorAmount', 'actionLink',
        ];
        foreach (get_object_vars($this) as $name => $value) {
            if (!in_array($name, $allowed, true) && $value !== null) {
                throw new UnsupportedTransactionException('Unsupported WP Access refund input: ' . $name . '.');
            }
        }
        if ($this->supplementaryData !== []) {
            throw new UnsupportedTransactionException('WP Access refund does not support supplementary data.');
        }
        if ($this->actionLink === null || $this->actionLink === '') {
            throw new ArgumentException('The selected payment does not contain the required refund link.');
        }
        if ($this->operation === self::FULL && $this->currency !== null) {
            throw new ArgumentException('Full WP Access refund does not accept currency.');
        }
        if ($this->operation === self::PARTIAL &&
            ($this->currency === null || !preg_match('/\A[A-Z]{3}\z/D', $this->currency))) {
            throw new ArgumentException('Partial refund requires an explicit three-letter uppercase currency.');
        }
        if (($this->operation === self::PARTIAL && $this->reference === null) ||
            ($this->reference !== null && (!mb_check_encoding($this->reference, 'UTF-8') ||
                mb_strlen($this->reference, 'UTF-8') < 1 || mb_strlen($this->reference, 'UTF-8') > 128))) {
            throw new ArgumentException('Refund reference must contain 1 to 128 valid UTF-8 characters.');
        }
    }

    public function getOperation(): string
    {
        return $this->operation;
    }

    public function getMinorAmount(): ?int
    {
        return $this->minorAmount;
    }

    public function getActionLink(): string
    {
        if ($this->actionLink === null || $this->actionLink === '') {
            throw new ArgumentException('The selected payment does not contain the required refund link.');
        }
        return $this->actionLink;
    }
}
