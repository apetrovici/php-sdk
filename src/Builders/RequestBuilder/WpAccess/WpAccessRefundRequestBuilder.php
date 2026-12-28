<?php

namespace GlobalPayments\Api\Builders\RequestBuilder\WpAccess;

use GlobalPayments\Api\Builders\BaseBuilder;
use GlobalPayments\Api\Builders\WpAccessRefundBuilder;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Entities\IRequestBuilder;
use GlobalPayments\Api\Entities\WpAccessRequest;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\Utils\WpAccessRefundLinkValidator;

class WpAccessRefundRequestBuilder implements IRequestBuilder
{
    public const MEDIA_TYPE = 'application/vnd.worldpay.payments-v7+json';

    public function buildRequest(BaseBuilder $builder, mixed $config): mixed
    {
        if (!$builder instanceof WpAccessRefundBuilder || !$config instanceof WpAccessConfig) {
            throw new ArgumentException('A WP Access refund builder and configuration are required.');
        }
        $builder->validateRefund();
        $target = WpAccessRefundLinkValidator::relativeTarget(
            $builder->getActionLink(),
            $config->resolveServiceUrl(),
            $config,
            $builder->getOperation()
        );
        $payload = [];
        if ($builder->reference !== null) {
            $payload['reference'] = $builder->reference;
        }
        if ($builder->getOperation() === WpAccessRefundBuilder::PARTIAL) {
            $payload['value'] = ['amount' => $builder->getMinorAmount(), 'currency' => $builder->currency];
        }
        $body = '';
        if ($payload !== []) {
            $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($body === false) {
                throw new ArgumentException('Unable to encode the WP Access refund request.');
            }
        }
        return new WpAccessRequest('POST', $target, $body, null, ['Accept' => self::MEDIA_TYPE]);
    }

    public function buildRequestFromJson(mixed $jsonRequest, mixed $config): mixed
    {
        throw new UnsupportedTransactionException('JSON request building is not supported for WP Access refund.');
    }

    public static function canProcess(?BaseBuilder $builder = null): bool
    {
        return $builder instanceof WpAccessRefundBuilder;
    }
}
