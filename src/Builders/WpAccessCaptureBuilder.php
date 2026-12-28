<?php

namespace GlobalPayments\Api\Builders;

use GlobalPayments\Api\Entities\Enums\TransactionModifier;
use GlobalPayments\Api\Entities\Enums\TransactionType;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Gateways\IAccessRequestGateway;
use GlobalPayments\Api\ServicesContainer;

class WpAccessCaptureBuilder extends ManagementBuilder
{
    public const FULL = 'full';
    public const PARTIAL = 'partial';

    private string $operation;
    private ?int $minorAmount;
    private ?string $actionLink;

    public function __construct(string $operation, ?array $links, $amount = null)
    {
        parent::__construct(TransactionType::CAPTURE);
        if (!in_array($operation, [self::FULL, self::PARTIAL], true)) {
            throw new ArgumentException('Unsupported WP Access capture operation.');
        }
        if ($operation === self::FULL && $amount !== null) {
            throw new ArgumentException('Full WP Access capture does not accept an amount.');
        }
        if ($operation === self::PARTIAL && (!is_int($amount) || $amount <= 0)) {
            throw new ArgumentException('Partial capture amount must be a positive integer in minor units.');
        }

        $relation = $operation === self::FULL ? 'cardPayments:settle' : 'cardPayments:partialSettle';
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
            throw new ArgumentException('Set a partial amount only through partialCapture().');
        }
        return $this;
    }

    public function withMultiCapture($sequence = 1, $paymentCount = 1): ManagementBuilder
    {
        throw new UnsupportedTransactionException('WP Access capture does not support sequence inputs.');
    }

    public function withIdempotencyKey($value)
    {
        throw new UnsupportedTransactionException('WP Access capture does not support idempotency keys.');
    }

    public function execute($configName = 'default')
    {
        $this->validateCapture();
        $client = ServicesContainer::instance()->getClient($configName);
        if (!$client instanceof IAccessRequestGateway) {
            throw new UnsupportedTransactionException('The configured gateway does not support WP Access capture.');
        }
        return $client->processBuilderRequest($this);
    }

    public function validateCapture(): void
    {
        if ($this->transactionType !== TransactionType::CAPTURE ||
            $this->transactionModifier !== TransactionModifier::NONE) {
            throw new ArgumentException('The WP Access capture operation cannot be changed.');
        }
        $allowed = [
            'transactionType', 'transactionModifier', 'currency', 'reference', 'supplementaryData',
            'validations', 'executed', 'operation', 'minorAmount', 'actionLink',
        ];
        foreach (get_object_vars($this) as $name => $value) {
            if (!in_array($name, $allowed, true) && $value !== null) {
                throw new UnsupportedTransactionException('Unsupported WP Access capture input: ' . $name . '.');
            }
        }
        if ($this->supplementaryData !== []) {
            throw new UnsupportedTransactionException('WP Access capture does not support supplementary data.');
        }
        if ($this->actionLink === null || $this->actionLink === '') {
            throw new ArgumentException('The selected payment does not contain the required capture link.');
        }
        if ($this->operation === self::FULL) {
            if ($this->currency !== null || $this->reference !== null) {
                throw new ArgumentException('Full WP Access capture does not accept currency or reference.');
            }
            return;
        }
        if ($this->currency === null || !preg_match('/\A[A-Z]{3}\z/D', $this->currency)) {
            throw new ArgumentException('Partial capture requires an explicit three-letter uppercase currency.');
        }
        if ($this->reference === null || !mb_check_encoding($this->reference, 'UTF-8') ||
            mb_strlen($this->reference, 'UTF-8') < 1 || mb_strlen($this->reference, 'UTF-8') > 128) {
            throw new ArgumentException('Partial capture reference must contain 1 to 128 valid UTF-8 characters.');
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
            throw new ArgumentException('The selected payment does not contain the required capture link.');
        }
        return $this->actionLink;
    }
}
