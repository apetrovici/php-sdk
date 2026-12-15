<?php

namespace GlobalPayments\Api\Tests\Unit\Utils;

use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\Utils\WpAccessNextLinkValidator;
use PHPUnit\Framework\TestCase;

class WpAccessNextLinkValidatorTest extends TestCase
{
    private WpAccessConfig $config;

    protected function setUp(): void
    {
        $this->config = new WpAccessConfig();
        $this->config->environment = Environment::TEST;
    }

    public function testRelativeAndAbsoluteLinksPreserveQuery(): void
    {
        $origin = 'https://try.access.worldpay.com';
        $target = '/paymentQueries/payments?cursor=a%2Fb%3D';
        $this->assertSame($target, WpAccessNextLinkValidator::relativeTarget($target, $origin, $this->config));
        $this->assertSame($target, WpAccessNextLinkValidator::relativeTarget($origin . $target, $origin, $this->config));
    }

    public function testUnsafeLinksAreRejected(): void
    {
        $origin = 'https://try.access.worldpay.com';
        foreach ([
            '//evil.example/paymentQueries/payments', 'https://evil.example/paymentQueries/payments',
            'http://try.access.worldpay.com/paymentQueries/payments',
            'https://try.access.worldpay.com:444/paymentQueries/payments',
            'https://user@try.access.worldpay.com/paymentQueries/payments',
            '/paymentQueries/../paymentQueries/payments', '/paymentQueries/%70ayments',
            '/paymentQueries/payments#fragment', "/paymentQueries/payments\r\nHeader: x",
            '/paymentQueries\payments',
        ] as $link) {
            try {
                WpAccessNextLinkValidator::relativeTarget($link, $origin, $this->config);
                $this->fail('Unsafe link was accepted.');
            } catch (ArgumentException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testCustomOriginRequiresOptInAndNoPrefix(): void
    {
        $origin = 'https://proxy.example';
        try {
            WpAccessNextLinkValidator::relativeTarget('/paymentQueries/payments', $origin, $this->config);
            $this->fail('Custom origin was accepted without opt-in.');
        } catch (ArgumentException $exception) {
            $this->assertStringContainsString('opt-in', $exception->getMessage());
        }
        $this->config->allowCustomOriginPagination = true;
        $this->assertSame(
            '/paymentQueries/payments',
            WpAccessNextLinkValidator::relativeTarget('/paymentQueries/payments', $origin, $this->config)
        );
        $this->expectException(ArgumentException::class);
        WpAccessNextLinkValidator::relativeTarget('/paymentQueries/payments', $origin . '/prefix', $this->config);
    }

    public function testOtherWorldpayEnvironmentIsRejectedEvenWithOptIn(): void
    {
        $this->config->allowCustomOriginPagination = true;
        $this->expectException(ArgumentException::class);
        WpAccessNextLinkValidator::relativeTarget(
            '/paymentQueries/payments',
            'https://access.worldpay.com',
            $this->config
        );
    }
}
