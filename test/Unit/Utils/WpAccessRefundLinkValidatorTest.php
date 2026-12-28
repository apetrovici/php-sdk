<?php

namespace GlobalPayments\Api\Tests\Unit\Utils;

use GlobalPayments\Api\Builders\WpAccessRefundBuilder;
use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\Utils\WpAccessRefundLinkValidator;
use PHPUnit\Framework\TestCase;

class WpAccessRefundLinkValidatorTest extends TestCase
{
    private WpAccessConfig $config;
    private string $origin = 'https://try.access.worldpay.com';

    protected function setUp(): void
    {
        $this->config = new WpAccessConfig();
        $this->config->environment = Environment::TEST;
    }

    public function testOfficialLinksKeepOpaqueEncoding(): void
    {
        foreach ([
            WpAccessRefundBuilder::FULL => '/payments/settlements/refunds/full/a+b=c%2B%3D',
            WpAccessRefundBuilder::PARTIAL => '/payments/settlements/refunds/partials/a+b=c%2B%3D',
        ] as $operation => $path) {
            $this->assertSame($path, WpAccessRefundLinkValidator::relativeTarget(
                $path, $this->origin, $this->config, $operation
            ));
            $this->assertSame($path, WpAccessRefundLinkValidator::relativeTarget(
                $this->origin . $path, $this->origin, $this->config, $operation
            ));
        }
        $this->config->environment = Environment::PRODUCTION;
        $path = '/payments/settlements/refunds/full/a';
        $this->assertSame($path, WpAccessRefundLinkValidator::relativeTarget(
            'https://access.worldpay.com' . $path,
            'https://access.worldpay.com',
            $this->config,
            WpAccessRefundBuilder::FULL
        ));
    }

    public function testUnsafeLinksAndOriginsAreRejected(): void
    {
        $path = '/payments/settlements/refunds/full/';
        foreach ([
            '//evil.example' . $path . 'x', 'https://evil.example' . $path . 'x',
            'http://try.access.worldpay.com' . $path . 'x', 'https://access.worldpay.com' . $path . 'x',
            'https://user@try.access.worldpay.com' . $path . 'x',
            'https://try.access.worldpay.com:444' . $path . 'x',
            $path . 'x?query=1', $path . 'x#fragment', $path . "x\r\nHeader: x", $path . 'x\y',
            $path . '.', $path . '..', $path . '%2e%2e', $path . '%2f', $path . '%5C',
            $path . '%252f', $path . '%00', $path . '%FF', $path . '%C0%AF',
            $path . '%3F', $path . '%23', $path . '%', $path . 'x/extra',
            '/payments/settlements/refunds/partials/x', $path,
        ] as $link) {
            try {
                WpAccessRefundLinkValidator::relativeTarget(
                    $link, $this->origin, $this->config, WpAccessRefundBuilder::FULL
                );
                $this->fail('Unsafe refund link was accepted.');
            } catch (ArgumentException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
        $this->config->allowCustomOriginPagination = true;
        foreach (['https://proxy.example', $this->origin . '/prefix', 'https://access.worldpay.com'] as $origin) {
            try {
                WpAccessRefundLinkValidator::relativeTarget(
                    $path . 'x', $origin, $this->config, WpAccessRefundBuilder::FULL
                );
                $this->fail('Unsafe refund origin was accepted.');
            } catch (ArgumentException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }
}
