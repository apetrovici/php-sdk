<?php

namespace GlobalPayments\Api\Builders;

use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\BuilderException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Gateways\IAccessRequestGateway;
use GlobalPayments\Api\ServicesContainer;
use GlobalPayments\Api\Utils\WpAccessTokenLinkValidator;

class WpAccessTokenBuilder extends BaseBuilder
{
    public const LIST = 'list';
    public const RETRIEVE = 'retrieve';
    public const DELETE = 'delete';

    public const NAMESPACE = 'namespace';
    public const HREF = 'tokenHref';
    public const LINK_DATA = 'linkData';

    private string $operation;
    private string $inputType;
    private ?string $value;

    public function __construct(string $operation, string $inputType, ?string $value)
    {
        parent::__construct();
        $this->operation = $operation;
        $this->inputType = $inputType;
        $this->value = $value;
        $this->validateToken();
    }

    protected function setupValidations()
    {
    }

    public function execute($configName = 'default')
    {
        $this->validateToken();
        $client = ServicesContainer::instance()->getClient($configName);
        if (!$client instanceof IAccessRequestGateway) {
            throw new UnsupportedTransactionException(
                'The configured gateway does not support WP Access token operations.'
            );
        }
        return $client->processBuilderRequest($this);
    }

    public function validateToken(): void
    {
        $validInput = $this->operation === self::LIST
            ? $this->inputType === self::NAMESPACE
            : in_array($this->inputType, [self::HREF, self::LINK_DATA], true);
        if (!in_array($this->operation, [self::LIST, self::RETRIEVE, self::DELETE], true) || !$validInput) {
            throw new UnsupportedTransactionException('Unsupported WP Access token operation.');
        }
        if ($this->value === null) {
            throw new BuilderException('Missing required ' . $this->inputType . '.');
        }
        if (trim($this->value) === '') {
            throw new ArgumentException($this->inputType . ' must not be blank.');
        }
        if ($this->inputType === self::NAMESPACE) {
            // Printable ASCII only (excludes space and controls); non-ASCII is deferred.
            if (strlen($this->value) > 64 || !preg_match('/\A[\x21-\x7E]+\z/D', $this->value) ||
                $this->value[0] === '_' || strpbrk($this->value, '&<') !== false) {
                throw new ArgumentException(
                    'namespace must be 1 to 64 printable ASCII characters, must not start with an underscore '
                    . 'and must not contain spaces, & or <.'
                );
            }
            return;
        }
        if (strlen($this->value) > WpAccessTokenLinkValidator::MAX_LENGTH) {
            throw new ArgumentException(
                $this->inputType . ' must not exceed ' . WpAccessTokenLinkValidator::MAX_LENGTH . ' characters.'
            );
        }
    }

    public function getOperation(): string
    {
        return $this->operation;
    }

    public function getInputType(): string
    {
        return $this->inputType;
    }

    public function getValue(): string
    {
        if ($this->value === null) {
            throw new BuilderException('Missing required ' . $this->inputType . '.');
        }
        return $this->value;
    }
}
