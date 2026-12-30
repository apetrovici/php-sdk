<?php

namespace GlobalPayments\Api\Builders\RequestBuilder\WpAccess;

use GlobalPayments\Api\Builders\AccessHppCreateTransactionBuilder;
use GlobalPayments\Api\Builders\BaseBuilder;
use GlobalPayments\Api\Entities\Address;
use GlobalPayments\Api\Entities\WpAccessRequest;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Entities\IRequestBuilder;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\Utils\ArrayUtils;
use GlobalPayments\Api\Utils\WpAccessUserAgentFormatter;

/**
 * Builds the wire request for the Worldpay Access HPP "Create a new
 * transaction" operation (`POST /payment_pages`).
 */
class AccessHppCreateTransactionRequestBuilder implements IRequestBuilder
{
    public function buildRequest(BaseBuilder $builder, mixed $config): mixed
    {
        if (!$builder instanceof AccessHppCreateTransactionBuilder) {
            throw new ArgumentException(
                'AccessHppCreateTransactionRequestBuilder can only build requests for '
                . 'AccessHppCreateTransactionBuilder.'
            );
        }

        if (!$config instanceof WpAccessConfig) {
            throw new ArgumentException(
                'AccessHppCreateTransactionRequestBuilder requires a WpAccessConfig instance.'
            );
        }

        $builder->validateHppRequest();
        $required = [
            'merchant' => ['entity' => $builder->merchantEntity],
            'narrative' => ['line1' => $builder->narrativeLine1],
            'transactionReference' => $builder->transactionReference,
            'value' => [
                'amount' => $builder->amount,
                'currency' => $builder->currency,
            ],
        ];

        $inputs = $builder->getHppInputs();
        $typed = [];
        if ($inputs['billingAddress'] !== null) {
            $typed['billingAddress'] = $this->mapAddress($inputs['billingAddress']);
        }
        if ($inputs['shippingAddress'] !== null) {
            $typed['riskData']['shipping']['address'] = $this->mapAddress($inputs['shippingAddress']);
        }
        if ($inputs['customer'] !== null) {
            if ($inputs['customer']['email'] !== null) {
                $typed['riskData']['account']['email'] = $inputs['customer']['email'];
            }
            foreach (['firstName', 'lastName'] as $name) {
                if ($inputs['customer'][$name] !== null) {
                    $typed['riskData']['transaction'][$name] = $inputs['customer'][$name];
                }
            }
        }
        if ($inputs['customerPhoneNumber'] !== null) {
            $typed['riskData']['transaction']['phoneNumber'] = $inputs['customerPhoneNumber'];
        }
        if ($inputs['threeDSEnabled'] === false) {
            $typed['threeDS'] = ['type' => 'disabled'];
        }
        if ($inputs['autoSettlement'] !== null) {
            $typed['settlement'] = ['auto' => $inputs['autoSettlement']];
        }
        if ($inputs['tokenCreation'] === true) {
            $typed['createToken'] = ['type' => 'worldpay'];
            foreach (['tokenOptIn' => 'optIn', 'tokenNamespace' => 'namespace',
                'tokenDescription' => 'description'] as $input => $field) {
                if ($inputs[$input] !== null) {
                    $typed['createToken'][$field] = $inputs[$input];
                }
            }
        }
        if ($inputs['customerAgreement'] !== null) {
            $typed['customerAgreement'] = $inputs['customerAgreement'];
        }
        $body = ArrayUtils::array_remove_empty(array_merge($builder->additionalFields, $required));
        $body = array_merge($body, $typed);
        $json = json_encode($body, JSON_UNESCAPED_SLASHES);

        $headers = [
            'WP-CorrelationId' => $builder->correlationId,
        ];
        if ($builder->userAgent !== null && $builder->userAgent !== '') {
            // The public property can bypass withUserAgent(), so check again.
            if (WpAccessUserAgentFormatter::containsControlCharacters($builder->userAgent)) {
                throw new ArgumentException('User-Agent must not contain control characters.');
            }
            $headers['User-Agent'] = $builder->userAgent;
        }

        return new WpAccessRequest('POST', '/payment_pages', $json, null, $headers);
    }

    private function mapAddress(Address $address): array
    {
        return array_filter([
            'address1' => $address->streetAddress1,
            'address2' => $address->streetAddress2,
            'address3' => $address->streetAddress3,
            'city' => $address->city,
            'state' => $address->getProvince(),
            'postalCode' => $address->postalCode,
            'countryCode' => $address->countryCode,
        ], static fn ($value) => $value !== null);
    }

    public function buildRequestFromJson(mixed $jsonRequest, mixed $config): mixed
    {
        throw new UnsupportedTransactionException(
            'AccessHppCreateTransactionRequestBuilder does not support buildRequestFromJson in this version.'
        );
    }

    public static function canProcess(?BaseBuilder $builder = null): bool
    {
        return $builder instanceof AccessHppCreateTransactionBuilder;
    }
}
