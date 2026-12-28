<?php

namespace GlobalPayments\Api\Builders;

use GlobalPayments\Api\Entities\Enums\TransactionModifier;
use GlobalPayments\Api\Entities\Enums\TransactionType;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Gateways\IAccessRequestGateway;
use GlobalPayments\Api\ServicesContainer;

class WpAccessCancelBuilder extends ManagementBuilder
{
    private ?string $actionLink;

    public function __construct(?array $links)
    {
        parent::__construct(TransactionType::VOID);
        $href = $links['cardPayments:cancel']['href'] ?? null;
        $this->actionLink = is_string($href) ? $href : null;
    }

    protected function setupValidations()
    {
    }

    public function withAmount($amount)
    {
        throw new ArgumentException('WP Access cancellation does not accept an amount.');
    }

    public function withMultiCapture($sequence = 1, $paymentCount = 1): ManagementBuilder
    {
        throw new UnsupportedTransactionException('WP Access cancellation does not support sequence inputs.');
    }

    public function withIdempotencyKey($value)
    {
        throw new UnsupportedTransactionException('WP Access cancellation does not support idempotency keys.');
    }

    public function execute($configName = 'default')
    {
        $this->validateCancel();
        $client = ServicesContainer::instance()->getClient($configName);
        if (!$client instanceof IAccessRequestGateway) {
            throw new UnsupportedTransactionException(
                'The configured gateway does not support WP Access cancellation.'
            );
        }
        return $client->processBuilderRequest($this);
    }

    public function validateCancel(): void
    {
        if ($this->transactionType !== TransactionType::VOID ||
            $this->transactionModifier !== TransactionModifier::NONE) {
            throw new ArgumentException('The WP Access cancellation operation cannot be changed.');
        }
        $allowed = [
            'transactionType', 'transactionModifier', 'currency', 'reference', 'supplementaryData',
            'validations', 'executed', 'actionLink',
        ];
        foreach (get_object_vars($this) as $name => $value) {
            if (!in_array($name, $allowed, true) && $value !== null) {
                throw new UnsupportedTransactionException('Unsupported WP Access cancellation input: ' . $name . '.');
            }
        }
        if ($this->supplementaryData !== []) {
            throw new UnsupportedTransactionException('WP Access cancellation does not support supplementary data.');
        }
        if ($this->actionLink === null || $this->actionLink === '') {
            throw new ArgumentException('The selected payment does not contain the required cancellation link.');
        }
        if ($this->currency !== null) {
            throw new ArgumentException('WP Access cancellation does not accept currency.');
        }
        if ($this->reference !== null && (!mb_check_encoding($this->reference, 'UTF-8') ||
            mb_strlen($this->reference, 'UTF-8') < 1 || mb_strlen($this->reference, 'UTF-8') > 128)) {
            throw new ArgumentException('Cancellation reference must contain 1 to 128 valid UTF-8 characters.');
        }
    }

    public function getActionLink(): string
    {
        if ($this->actionLink === null || $this->actionLink === '') {
            throw new ArgumentException('The selected payment does not contain the required cancellation link.');
        }
        return $this->actionLink;
    }
}
