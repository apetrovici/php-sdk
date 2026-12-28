<?php

namespace GlobalPayments\Api\Builders\RequestBuilder\WpAccess;

use GlobalPayments\Api\Builders\BaseBuilder;
use GlobalPayments\Api\Builders\WpAccessCancelBuilder;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Entities\IRequestBuilder;
use GlobalPayments\Api\Entities\WpAccessRequest;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\Utils\WpAccessCancelLinkValidator;

class WpAccessCancelRequestBuilder implements IRequestBuilder
{
    public const MEDIA_TYPE = 'application/vnd.worldpay.payments-v7+json';

    public function buildRequest(BaseBuilder $builder, mixed $config): mixed
    {
        if (!$builder instanceof WpAccessCancelBuilder || !$config instanceof WpAccessConfig) {
            throw new ArgumentException('A WP Access cancellation builder and configuration are required.');
        }
        $builder->validateCancel();
        $target = WpAccessCancelLinkValidator::relativeTarget(
            $builder->getActionLink(),
            $config->resolveServiceUrl(),
            $config
        );
        $body = '';
        if ($builder->reference !== null) {
            $body = json_encode(['reference' => $builder->reference], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($body === false) {
                throw new ArgumentException('Unable to encode the WP Access cancellation request.');
            }
        }
        return new WpAccessRequest('POST', $target, $body, null, ['Accept' => self::MEDIA_TYPE]);
    }

    public function buildRequestFromJson(mixed $jsonRequest, mixed $config): mixed
    {
        throw new UnsupportedTransactionException('JSON request building is not supported for WP Access cancellation.');
    }

    public static function canProcess(?BaseBuilder $builder = null): bool
    {
        return $builder instanceof WpAccessCancelBuilder;
    }
}
