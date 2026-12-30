<?php

namespace GlobalPayments\Api\Builders\RequestBuilder\WpAccess;

use GlobalPayments\Api\Builders\BaseBuilder;
use GlobalPayments\Api\Builders\WpAccessTokenBuilder;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Entities\IRequestBuilder;
use GlobalPayments\Api\Entities\WpAccessRequest;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\Utils\WpAccessTokenLinkValidator;

class WpAccessTokenRequestBuilder implements IRequestBuilder
{
    public const MEDIA_TYPE = 'application/vnd.worldpay.tokens-v3.hal+json';

    public function buildRequest(BaseBuilder $builder, mixed $config): mixed
    {
        if (!$builder instanceof WpAccessTokenBuilder || !$config instanceof WpAccessConfig) {
            throw new ArgumentException('A WP Access token builder and configuration are required.');
        }
        $builder->validateToken();
        $headers = ['Accept' => self::MEDIA_TYPE];
        if ($builder->getOperation() === WpAccessTokenBuilder::LIST) {
            return new WpAccessRequest('GET', '/tokens', null, ['namespace' => $builder->getValue()], $headers);
        }
        $endpoint = self::target($builder, $config->resolveServiceUrl(), $config);
        $verb = $builder->getOperation() === WpAccessTokenBuilder::DELETE ? 'DELETE' : 'GET';
        return new WpAccessRequest($verb, $endpoint, null, null, $headers);
    }

    public static function target(WpAccessTokenBuilder $builder, string $serviceUrl, WpAccessConfig $config): string
    {
        if ($builder->getInputType() === WpAccessTokenBuilder::LINK_DATA) {
            return WpAccessTokenLinkValidator::linkDataTarget($builder->getValue(), $serviceUrl, $config);
        }
        return WpAccessTokenLinkValidator::relativeTarget($builder->getValue(), $serviceUrl, $config);
    }

    public function buildRequestFromJson(mixed $jsonRequest, mixed $config): mixed
    {
        throw new UnsupportedTransactionException('JSON request building is not supported for WP Access tokens.');
    }

    public static function canProcess(?BaseBuilder $builder = null): bool
    {
        return $builder instanceof WpAccessTokenBuilder;
    }
}
