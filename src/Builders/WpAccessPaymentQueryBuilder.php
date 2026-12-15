<?php

namespace GlobalPayments\Api\Builders;

use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Gateways\IAccessRequestGateway;
use GlobalPayments\Api\ServicesContainer;

class WpAccessPaymentQueryBuilder extends BaseBuilder
{
    public const REFERENCE = 'reference';
    public const PAYMENT_ID = 'paymentId';
    public const ARCHIVE = 'archive';
    public const NEXT = 'next';

    private string $mode;
    private string $value;
    private ?string $entityReference;

    public function __construct(string $mode, string $value, ?string $entityReference = null)
    {
        parent::__construct();
        $this->mode = $mode;
        $this->value = $value;
        $this->entityReference = $entityReference;
        $this->validateQuery();
    }

    protected function setupValidations()
    {
    }

    public function execute($configName = 'default')
    {
        $this->validateQuery();
        $client = ServicesContainer::instance()->getClient($configName);
        if (!$client instanceof IAccessRequestGateway) {
            throw new UnsupportedTransactionException('The configured gateway does not support WP Access queries.');
        }
        return $client->processBuilderRequest($this);
    }

    public function validateQuery(): void
    {
        if (!in_array($this->mode, [self::REFERENCE, self::PAYMENT_ID, self::ARCHIVE, self::NEXT], true)) {
            throw new UnsupportedTransactionException('Unsupported payment query mode.');
        }
        $parameter = $this->mode === self::PAYMENT_ID ? 'paymentId' :
            ($this->mode === self::NEXT ? 'nextLink' : 'transactionReference');
        if (trim($this->value) === '' || preg_match('/[\x00-\x1f\x7f]/', $this->value)) {
            throw new ArgumentException($parameter . ' must not be blank or contain control characters.');
        }
        if ($this->mode === self::PAYMENT_ID && in_array($this->value, ['.', '..'], true)) {
            throw new ArgumentException('paymentId must not be a path segment.');
        }
        if ($this->mode === self::ARCHIVE) {
            if ($this->entityReference === null || trim($this->entityReference) === '' ||
                preg_match('/[\x00-\x1f\x7f]/', $this->entityReference)) {
                throw new ArgumentException('entityReference must not be blank or contain control characters.');
            }
        } elseif ($this->entityReference !== null) {
            throw new ArgumentException('entityReference is only supported for archive queries.');
        }
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function getEntityReference(): ?string
    {
        return $this->entityReference;
    }
}
