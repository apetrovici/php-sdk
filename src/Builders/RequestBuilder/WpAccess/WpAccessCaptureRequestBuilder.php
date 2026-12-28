<?php

namespace GlobalPayments\Api\Builders\RequestBuilder\WpAccess;

use GlobalPayments\Api\Builders\BaseBuilder;
use GlobalPayments\Api\Builders\WpAccessCaptureBuilder;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Entities\IRequestBuilder;
use GlobalPayments\Api\Entities\WpAccessRequest;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\Utils\WpAccessCaptureLinkValidator;

class WpAccessCaptureRequestBuilder implements IRequestBuilder
{
    public const MEDIA_TYPE = 'application/vnd.worldpay.payments-v7+json';

    public function buildRequest(BaseBuilder $builder, mixed $config): mixed
    {
        if (!$builder instanceof WpAccessCaptureBuilder || !$config instanceof WpAccessConfig) {
            throw new ArgumentException('A WP Access capture builder and configuration are required.');
        }
        $builder->validateCapture();
        $target = WpAccessCaptureLinkValidator::relativeTarget(
            $builder->getActionLink(),
            $config->resolveServiceUrl(),
            $config,
            $builder->getOperation()
        );
        $body = '';
        if ($builder->getOperation() === WpAccessCaptureBuilder::PARTIAL) {
            $body = json_encode([
                'reference' => $builder->reference,
                'value' => ['amount' => $builder->getMinorAmount(), 'currency' => $builder->currency],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($body === false) {
                throw new ArgumentException('Unable to encode the WP Access capture request.');
            }
        }
        return new WpAccessRequest('POST', $target, $body, null, ['Accept' => self::MEDIA_TYPE]);
    }

    public function buildRequestFromJson(mixed $jsonRequest, mixed $config): mixed
    {
        throw new UnsupportedTransactionException('JSON request building is not supported for WP Access capture.');
    }

    public static function canProcess(?BaseBuilder $builder = null): bool
    {
        return $builder instanceof WpAccessCaptureBuilder;
    }
}
