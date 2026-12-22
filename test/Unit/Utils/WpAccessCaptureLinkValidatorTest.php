<?php

namespace GlobalPayments\Api\Tests\Unit\Utils;

use GlobalPayments\Api\Builders\WpAccessCaptureBuilder;
use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\Utils\WpAccessCaptureLinkValidator;
use PHPUnit\Framework\TestCase;

class WpAccessCaptureLinkValidatorTest extends TestCase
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
            WpAccessCaptureBuilder::FULL => '/payments/settlements/full/a+b=c%2B%3D',
            WpAccessCaptureBuilder::PARTIAL => '/payments/settlements/partials/a+b=c%2B%3D',
        ] as $operation => $path) {
            $this->assertSame($path, WpAccessCaptureLinkValidator::relativeTarget(
                $path, $this->origin, $this->config, $operation
            ));
            $this->assertSame($path, WpAccessCaptureLinkValidator::relativeTarget(
                $this->origin . $path, $this->origin, $this->config, $operation
            ));
        }
        $this->config->environment = Environment::PRODUCTION;
        $path = '/payments/settlements/full/a';
        $this->assertSame($path, WpAccessCaptureLinkValidator::relativeTarget(
            'https://access.worldpay.com' . $path,
            'https://access.worldpay.com',
            $this->config,
            WpAccessCaptureBuilder::FULL
        ));
    }

    public function testUnsafeLinksAndOriginsAreRejected(): void
    {
        $path = '/payments/settlements/full/';
        foreach ([
            '//evil.example' . $path . 'x', 'https://evil.example' . $path . 'x',
            'http://try.access.worldpay.com' . $path . 'x', 'https://access.worldpay.com' . $path . 'x',
            'https://user@try.access.worldpay.com' . $path . 'x',
            'https://try.access.worldpay.com:444' . $path . 'x',
            $path . 'x?query=1', $path . 'x#fragment', $path . "x\r\nHeader: x", $path . 'x\y',
            $path . '.', $path . '..', $path . '%2e%2e', $path . '%2f', $path . '%5C',
            $path . '%252f', $path . '%00', $path . '%FF', $path . '%C0%AF',
            $path . '%3F', $path . '%23', $path . '%', $path . 'x/extra',
            '/payments/settlements/partials/x', '/payments/settlements/full/',
        ] as $link) {
            try {
                WpAccessCaptureLinkValidator::relativeTarget(
                    $link, $this->origin, $this->config, WpAccessCaptureBuilder::FULL
                );
                $this->fail('Unsafe capture link was accepted.');
            } catch (ArgumentException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
        $this->config->allowCustomOriginPagination = true;
        foreach (['https://proxy.example', $this->origin . '/prefix', 'https://access.worldpay.com'] as $origin) {
            try {
                WpAccessCaptureLinkValidator::relativeTarget(
                    $path . 'x', $origin, $this->config, WpAccessCaptureBuilder::FULL
                );
                $this->fail('Unsafe capture origin was accepted.');
            } catch (ArgumentException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }
}
