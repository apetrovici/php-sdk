<?php

namespace GlobalPayments\Api\Tests\Unit\Utils;

use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\Utils\WpAccessCancelLinkValidator;
use PHPUnit\Framework\TestCase;

class WpAccessCancelLinkValidatorTest extends TestCase
{
    public function testOfficialLinksKeepOpaqueEncoding(): void
    {
        $config = new WpAccessConfig();
        $config->environment = Environment::TEST;
        $origin = 'https://try.access.worldpay.com';
        $path = '/payments/authorizations/cancellations/a+b=c%2B%3D';
        $this->assertSame($path, WpAccessCancelLinkValidator::relativeTarget($path, $origin, $config));
        $this->assertSame($path, WpAccessCancelLinkValidator::relativeTarget($origin . $path, $origin, $config));
        $config->environment = Environment::PRODUCTION;
        $origin = 'https://access.worldpay.com';
        $this->assertSame($path, WpAccessCancelLinkValidator::relativeTarget($origin . $path, $origin, $config));
    }

    public function testUnsafeLinksAndOriginsAreRejected(): void
    {
        $config = new WpAccessConfig();
        $config->environment = Environment::TEST;
        $origin = 'https://try.access.worldpay.com';
        $path = '/payments/authorizations/cancellations/';
        foreach ([
            '//evil.example' . $path . 'x', 'https://evil.example' . $path . 'x',
            'http://try.access.worldpay.com' . $path . 'x', 'https://access.worldpay.com' . $path . 'x',
            'https://user@try.access.worldpay.com' . $path . 'x', 'https://try.access.worldpay.com:444' . $path . 'x',
            $path . 'x?query=1', $path . 'x#fragment', $path . "x\r\nHeader: x", $path . 'x\y',
            $path . '.', $path . '..', $path . '%2e%2e', $path . '%2f', $path . '%5C',
            $path . '%252f', $path . '%00', $path . '%FF', $path . '%C0%AF',
            $path . '%3F', $path . '%23', $path . '%', $path . 'x/extra', $path . 'partials/x', $path,
        ] as $link) {
            try {
                WpAccessCancelLinkValidator::relativeTarget($link, $origin, $config);
                $this->fail('Unsafe cancellation link was accepted.');
            } catch (ArgumentException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
        $config->allowCustomOriginPagination = true;
        foreach (['https://proxy.example', $origin . '/prefix', 'https://access.worldpay.com'] as $badOrigin) {
            try {
                WpAccessCancelLinkValidator::relativeTarget($path . 'x', $badOrigin, $config);
                $this->fail('Unsafe cancellation origin was accepted.');
            } catch (ArgumentException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }
}
