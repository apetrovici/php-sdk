<?php

namespace GlobalPayments\Api\Builders;

use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\BuilderException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Entities\Address;
use GlobalPayments\Api\Entities\Customer;
use GlobalPayments\Api\Entities\Enums\IsoCountries;
use GlobalPayments\Api\Entities\WpAccess\ResultUrls;
use GlobalPayments\Api\Gateways\IAccessRequestGateway;
use GlobalPayments\Api\ServicesContainer;
use GlobalPayments\Api\Utils\GenerationUtils;
use GlobalPayments\Api\Utils\WpAccessUserAgentFormatter;

/**
 * Fluent builder for the Worldpay Access HPP "Create a new transaction"
 * operation (`POST /payment_pages`).
 *
 * Less common optional top-level objects (fraud, fundsTransfer, hostedCustomization,
 * hostedProperties, locale, paymentInstrument and riskData) are accepted
 * via `withAdditionalField()` as a
 * deliberate simplification instead of a dedicated setter per nested object;
 * this builder does not validate their internal structure.
 */
class AccessHppCreateTransactionBuilder extends BaseBuilder
{
    public ?string $merchantEntity = null;
    public ?string $narrativeLine1 = null;
    public ?string $transactionReference = null;
    public ?int $amount = null;
    public ?string $currency = null;
    public ?string $correlationId = null;
    public ?string $userAgent = null;

    /** @var array<string, mixed> */
    public array $additionalFields = [];

    private ?Address $billingAddress = null;
    private ?Address $shippingAddress = null;
    /** @var array<string, mixed>|null */
    private ?array $customer = null;
    private ?string $customerPhoneNumber = null;
    private ?bool $threeDSEnabled = null;
    private ?bool $autoSettlement = null;
    private ?bool $tokenCreation = null;
    private ?string $tokenOptIn = null;
    private ?string $tokenNamespace = null;
    private ?string $tokenDescription = null;
    /** @var array<string, string>|null */
    private ?array $customerAgreement = null;

    /**
     * Last typed configuration; additionalFields holds the outbound snapshot.
     *
     * @var ResultUrls
     */
    private ResultUrls $resultUrls;

    public function __construct()
    {
        parent::__construct();
        $this->resultUrls = new ResultUrls();
    }

    public function withMerchantEntity(string $merchantEntity): self
    {
        $this->merchantEntity = $merchantEntity;
        return $this;
    }

    public function withNarrativeLine1(string $narrativeLine1): self
    {
        $this->narrativeLine1 = $narrativeLine1;
        return $this;
    }

    public function withTransactionReference(string $transactionReference): self
    {
        if (trim($transactionReference) === '') {
            throw new ArgumentException(
                'Transaction reference must not be empty.'
            );
        }
        $this->validateTransactionReference($transactionReference);

        $this->transactionReference = $transactionReference;
        return $this;
    }

    public function withAmount(int $amount): self
    {
        if ($amount <= 0) {
            throw new ArgumentException(
                'Invalid order amount. Amount must be a positive integer in minor units.'
            );
        }

        $this->amount = $amount;
        return $this;
    }

    public function withCurrency(string $currency): self
    {
        if (strlen($currency) !== 3) {
            throw new ArgumentException('Currency must be a 3-character code');
        }

        $this->currency = strtoupper($currency);
        return $this;
    }

    public function withBillingAddress(Address $address): self
    {
        $this->billingAddress = clone $address;
        return $this;
    }

    public function withShippingAddress(Address $address): self
    {
        $this->shippingAddress = clone $address;
        return $this;
    }

    public function withCustomer(Customer $customer): self
    {
        $this->customer = [
            'firstName' => $customer->firstName,
            'lastName' => $customer->lastName,
            'email' => $customer->email,
        ];
        return $this;
    }

    public function withCustomerPhoneNumber(string $phoneNumber): self
    {
        $this->validatePhoneNumber($phoneNumber);
        $this->customerPhoneNumber = $phoneNumber;
        return $this;
    }

    public function withThreeDS(bool $enabled): self
    {
        $this->threeDSEnabled = $enabled;
        return $this;
    }

    public function withAutoSettlement(bool $enabled): self
    {
        $this->autoSettlement = $enabled;
        return $this;
    }

    public function withTokenCreation(bool $enabled): self
    {
        $this->tokenCreation = $enabled;
        return $this;
    }

    public function withTokenOptIn(string $optIn): self
    {
        $this->tokenOptIn = $optIn;
        return $this;
    }

    public function withTokenNamespace(string $namespace): self
    {
        $this->tokenNamespace = $namespace;
        return $this;
    }

    public function withTokenDescription(string $description): self
    {
        $this->tokenDescription = $description;
        return $this;
    }

    public function withCustomerAgreement(string $type, string $storedCardUsage): self
    {
        $this->customerAgreement = ['type' => $type, 'storedCardUsage' => $storedCardUsage];
        return $this;
    }

    /**
     * Sets the `WP-CorrelationId` header value for this request.
     *
     * If not supplied, one is generated via `GenerationUtils::getGuid()`.
     */
    public function withCorrelationId(string $correlationId): self
    {
        $this->correlationId = $correlationId;
        return $this;
    }

    /**
     * Replaces the whole `User-Agent` header for this request only; the next
     * request sends the configured value again. The value is sent as given
     * (not cleaned or truncated).
     *
     * @throws ArgumentException When the value contains a control character (including tab) or DEL.
     */
    public function withUserAgent(string $userAgent): self
    {
        if (WpAccessUserAgentFormatter::containsControlCharacters($userAgent)) {
            throw new ArgumentException('User-Agent must not contain control characters.');
        }
        $this->userAgent = $userAgent;
        return $this;
    }

    /**
     * Sets optional text displayed to the customer on the payment pages.
     */
    public function withDescription(string $description): self
    {
        return $this->withAdditionalField('description', $description);
    }

    /**
     * Replaces the optional result URLs with a validated snapshot.
     * Null endpoints are omitted; an all-null object clears previous URLs.
     * The last call to this method or withAdditionalField('resultURLs', ...) wins.
     *
     * $urls = new ResultUrls();
     * $urls->successUrl = 'https://example.test/payment/success';
     * $builder->withResultUrls($urls);
     *
     * Validation rules are defined by ResultUrls::validate().
     *
     * @throws ArgumentException When a supplied endpoint is not a valid URL.
     */
    public function withResultUrls(ResultUrls $resultUrls): self
    {
        $errors = $resultUrls->validate();
        if ($errors !== []) {
            throw new ArgumentException($errors[0]);
        }

        $this->resultUrls->successUrl = $resultUrls->successUrl;
        $this->resultUrls->pendingUrl = $resultUrls->pendingUrl;
        $this->resultUrls->failureUrl = $resultUrls->failureUrl;
        $this->resultUrls->errorUrl = $resultUrls->errorUrl;
        $this->resultUrls->cancelUrl = $resultUrls->cancelUrl;
        $this->resultUrls->expiryUrl = $resultUrls->expiryUrl;

        $mappedUrls = [];
        foreach ([
            'successURL' => $this->resultUrls->successUrl,
            'pendingURL' => $this->resultUrls->pendingUrl,
            'failureURL' => $this->resultUrls->failureUrl,
            'errorURL' => $this->resultUrls->errorUrl,
            'cancelURL' => $this->resultUrls->cancelUrl,
            'expiryURL' => $this->resultUrls->expiryUrl,
        ] as $field => $url) {
            if ($url === null) {
                continue;
            }

            $mappedUrls[$field] = $url;
        }

        return $this->withAdditionalField('resultURLs', $mappedUrls);
    }

    /**
     * Adds (or overwrites) a top-level optional request field, e.g.
     * `withAdditionalField('resultURLs', ['successURL' => '...'])`.
     *
     * @param string $key
     * @param mixed $value
     *
     * @return self
     */
    public function withAdditionalField(string $key, mixed $value): self
    {
        $this->additionalFields[$key] = $value;
        return $this;
    }

    protected function setupValidations()
    {
        // Required-field validation is performed explicitly in execute()
        // rather than through the TransactionType-keyed Validations system,
        // which this operation does not use.
    }

    public function execute($configName = 'default')
    {
        $this->validateHppRequest();

        if (empty($this->correlationId)) {
            $this->correlationId = GenerationUtils::getGuid();
        }

        $client = ServicesContainer::instance()->getClient($configName);
        if (!$client instanceof IAccessRequestGateway) {
            throw new UnsupportedTransactionException(
                'The configured gateway does not support WP Access HPP transaction creation.'
            );
        }

        return $client->processBuilderRequest($this);
    }

    /** @internal Used by the Access request builder before transport. */
    public function validateHppRequest(): void
    {
        $this->validateRequiredFields();
        $this->validateTransactionReference($this->transactionReference ?? '');

        if ($this->billingAddress !== null && array_key_exists('billingAddress', $this->additionalFields)) {
            throw new ArgumentException('billingAddress cannot be supplied as both typed and additional fields.');
        }
        if (($this->shippingAddress !== null || $this->customer !== null || $this->customerPhoneNumber !== null)
            && array_key_exists('riskData', $this->additionalFields)) {
            throw new ArgumentException('riskData cannot be supplied with typed customer or shipping fields.');
        }
        if ($this->threeDSEnabled !== null && array_key_exists('threeDS', $this->additionalFields)) {
            throw new ArgumentException('threeDS cannot be supplied as both typed and additional fields.');
        }
        if ($this->autoSettlement !== null && array_key_exists('settlement', $this->additionalFields)) {
            throw new ArgumentException('settlement cannot be supplied as both typed and additional fields.');
        }
        if (($this->tokenCreation !== null || $this->tokenOptIn !== null ||
            $this->tokenNamespace !== null || $this->tokenDescription !== null) &&
            array_key_exists('createToken', $this->additionalFields)) {
            throw new ArgumentException('createToken cannot be supplied as both typed and additional fields.');
        }
        if ($this->billingAddress !== null) {
            $this->validateAddress($this->billingAddress, false);
        }
        if ($this->shippingAddress !== null) {
            $this->validateAddress($this->shippingAddress, true);
        }
        if ($this->customer !== null) {
            $this->validateOptionalString($this->customer['firstName'], 'riskData.transaction.firstName', 1, 22);
            $this->validateOptionalString($this->customer['lastName'], 'riskData.transaction.lastName', 1, 22);
            $email = $this->customer['email'];
            $this->validateOptionalString($email, 'riskData.account.email', 3, 128);
            if ($email !== null && !preg_match('/^(.+@.+\..+)?$/D', $email)) {
                throw new ArgumentException('Invalid riskData.account.email.');
            }
        }
        if ($this->customerPhoneNumber !== null) {
            $this->validatePhoneNumber($this->customerPhoneNumber);
        }
    }

    /** @internal Returns the validated snapshots to the Access request builder. */
    public function getHppInputs(): array
    {
        return [
            'billingAddress' => $this->billingAddress !== null ? clone $this->billingAddress : null,
            'shippingAddress' => $this->shippingAddress !== null ? clone $this->shippingAddress : null,
            'customer' => $this->customer,
            'customerPhoneNumber' => $this->customerPhoneNumber,
            'threeDSEnabled' => $this->threeDSEnabled,
            'autoSettlement' => $this->autoSettlement,
            'tokenCreation' => $this->tokenCreation,
            'tokenOptIn' => $this->tokenOptIn,
            'tokenNamespace' => $this->tokenNamespace,
            'tokenDescription' => $this->tokenDescription,
            'customerAgreement' => $this->customerAgreement,
        ];
    }

    private function validateAddress(Address $address, bool $shipping): void
    {
        $prefix = $shipping ? 'riskData.shipping.address.' : 'billingAddress.';
        $country = $address->countryCode;
        if ($shipping) {
            foreach (['address1' => 'streetAddress1', 'city' => 'city',
                'countryCode' => 'countryCode', 'postalCode' => 'postalCode'] as $field => $property) {
                $value = $address->$property;
                if ($value === null || (is_string($value) && trim($value) === '')) {
                    throw new BuilderException('Missing required ' . $prefix . $field . '.');
                }
            }
        }
        if ($country !== null) {
            if (!is_string($country) || !preg_match('/^[A-Za-z]{2}$/D', $country)) {
                throw new ArgumentException('Invalid ' . $prefix . 'countryCode.');
            }
            $country = strtoupper($country);
            if (!in_array($country, array_column(IsoCountries::$allCountries, 'alpha2'), true)) {
                throw new ArgumentException('Invalid ' . $prefix . 'countryCode.');
            }
            $address->countryCode = $country;
        }
        if (!$shipping && $country !== 'IE' &&
            ($address->postalCode === null ||
                (is_string($address->postalCode) && trim($address->postalCode) === ''))) {
            throw new BuilderException('Missing required billingAddress.postalCode.');
        } elseif (!$shipping && $country === 'IE' && is_string($address->postalCode) &&
            trim($address->postalCode) === '') {
            throw new ArgumentException('Invalid billingAddress.postalCode.');
        }
        foreach (['address1' => 'streetAddress1', 'address2' => 'streetAddress2',
            'address3' => 'streetAddress3'] as $field => $property) {
            $min = $shipping && $field === 'address1' ? 1 : 0;
            $this->validateOptionalString($address->$property, $prefix . $field, $min, $shipping ? 80 : 85);
        }
        $this->validateOptionalString($address->city, $prefix . 'city', $shipping ? 1 : 0, 50);
        $this->validateOptionalString(
            $address->getProvince(),
            $prefix . 'state',
            $shipping ? 1 : 0,
            $shipping ? 30 : 50
        );
        $this->validateOptionalString($address->postalCode, $prefix . 'postalCode', $shipping ? 1 : 0, 15);
    }

    private function validateOptionalString($value, string $field, int $min, int $max): void
    {
        if ($value !== null && (!is_string($value) || mb_strlen($value, 'UTF-8') < $min ||
            mb_strlen($value, 'UTF-8') > $max)) {
            throw new ArgumentException('Invalid ' . $field . '.');
        }
    }

    private function validatePhoneNumber(string $phoneNumber): void
    {
        if (!preg_match('/^[0-9]{4,20}$/D', $phoneNumber)) {
            throw new ArgumentException('Invalid riskData.transaction.phoneNumber.');
        }
    }

    private function validateTransactionReference(string $reference): void
    {
        if (strlen($reference) > 64 ||
            !preg_match('~^[a-zA-Z0-9_\\/!@#$%()*=.:;?\\[\\]{}\\x7e+\\-]+$~D', $reference)) {
            throw new ArgumentException('Invalid transactionReference.');
        }
    }

    private function validateRequiredFields(): void
    {
        $missing = [];
        foreach ([
            'merchantEntity' => $this->merchantEntity,
            'narrativeLine1' => $this->narrativeLine1,
            'transactionReference' => $this->transactionReference,
            'amount' => $this->amount,
            'currency' => $this->currency,
        ] as $field => $value) {
            if ($value === null || $value === '') {
                $missing[] = $field;
            }
        }

        if (!empty($missing)) {
            throw new BuilderException(
                sprintf(
                    'AccessHppCreateTransactionBuilder is missing required field(s): %s.',
                    implode(', ', $missing)
                )
            );
        }
    }
}
