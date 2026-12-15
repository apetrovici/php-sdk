<?php

namespace GlobalPayments\Api\Builders\RequestBuilder\WpAccess;

use GlobalPayments\Api\Builders\BaseBuilder;
use GlobalPayments\Api\Builders\WpAccessPaymentQueryBuilder;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Entities\IRequestBuilder;
use GlobalPayments\Api\Entities\WpAccessRequest;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\Utils\WpAccessNextLinkValidator;

class WpAccessPaymentQueryRequestBuilder implements IRequestBuilder
{
    public const MEDIA_TYPE = 'application/vnd.worldpay.payment-queries-v1.hal+json';

    public function buildRequest(BaseBuilder $builder, mixed $config): mixed
    {
        if (!$builder instanceof WpAccessPaymentQueryBuilder || !$config instanceof WpAccessConfig) {
            throw new ArgumentException('A WP Access query builder and configuration are required.');
        }
        $builder->validateQuery();
        $mode = $builder->getMode();
        $endpoint = '/paymentQueries/payments';
        $params = null;
        if ($mode === WpAccessPaymentQueryBuilder::REFERENCE) {
            $params = ['transactionReference' => $builder->getValue()];
        } elseif ($mode === WpAccessPaymentQueryBuilder::PAYMENT_ID) {
            $endpoint .= '/' . rawurlencode($builder->getValue());
        } elseif ($mode === WpAccessPaymentQueryBuilder::ARCHIVE) {
            $endpoint = '/paymentQueries/archivedPayments';
            $params = [
                'transactionReference' => $builder->getValue(),
                'entityReference' => $builder->getEntityReference()
            ];
        } else {
            $endpoint = WpAccessNextLinkValidator::relativeTarget(
                $builder->getValue(),
                $config->resolveServiceUrl(),
                $config
            );
        }
        return new WpAccessRequest('GET', $endpoint, null, $params, ['Accept' => self::MEDIA_TYPE]);
    }

    public function buildRequestFromJson(mixed $jsonRequest, mixed $config): mixed
    {
        throw new UnsupportedTransactionException('JSON request building is not supported for WP Access queries.');
    }

    public static function canProcess(?BaseBuilder $builder = null): bool
    {
        return $builder instanceof WpAccessPaymentQueryBuilder;
    }
}
