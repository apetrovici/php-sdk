<?php

namespace GlobalPayments\Api\Tests\Unit\Utils;

use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\Utils\WpAccessTokenLinkValidator;
use PHPUnit\Framework\TestCase;

class WpAccessTokenLinkValidatorTest extends TestCase
{
    private const TRY = 'https://try.access.worldpay.com';
    private const LIVE = 'https://access.worldpay.com';

    private function config(?string $environment = Environment::TEST): WpAccessConfig
    {
        $config = new WpAccessConfig();
        $config->environment = $environment;
        return $config;
    }

    public function testAcceptsHrefsAndLinkDataUnchanged(): void
    {
        $this->assertSame('/tokens/syntheticA1', WpAccessTokenLinkValidator::relativeTarget(
            self::TRY . '/tokens/syntheticA1', self::TRY, $this->config()
        ));
        $this->assertSame('/tokens/synthetic=', WpAccessTokenLinkValidator::relativeTarget(
            self::LIVE . '/tokens/synthetic=', self::LIVE . '/', $this->config(Environment::PRODUCTION)
        ));
        $this->assertSame('/tokens/a%41b', WpAccessTokenLinkValidator::relativeTarget(
            '/tokens/a%41b', self::TRY, $this->config()
        ));
        $this->assertSame('/tokens/syntheticLinkData', WpAccessTokenLinkValidator::linkDataTarget(
            'syntheticLinkData', self::TRY, $this->config()
        ));
        $max = '/tokens/' . str_repeat('a', 1024 - strlen('/tokens/'));
        $this->assertSame($max, WpAccessTokenLinkValidator::relativeTarget($max, self::TRY, $this->config()));
    }

    public static function rejectedLinks(): array
    {
        return [
            'foreign host' => ['https://evil.example/tokens/secret'],
            'http' => ['http://try.access.worldpay.com/tokens/secret'],
            'wrong environment' => [self::LIVE . '/tokens/secret'],
            'port' => [self::TRY . ':8443/tokens/secret'],
            'userinfo' => ['https://user@try.access.worldpay.com/tokens/secret'],
            'query' => ['/tokens/secret?x=1'],
            'fragment' => ['/tokens/secret#x'],
            'two segments' => ['/tokens/secret/more'],
            'wrong prefix' => ['/payments/secret'],
            'empty segment' => ['/tokens/'],
            'protocol relative' => ['//evil.example/tokens/secret'],
            'encoded slash' => ['/tokens/sec%2Fret'],
            'encoded percent' => ['/tokens/sec%25ret'],
            'dot' => ['/tokens/.'],
            'dot dot' => ['/tokens/..'],
            'encoded dot dot' => ['/tokens/%2E%2E'],
            'backslash' => ['/tokens/sec\\ret'],
            'whitespace' => ['/tokens/sec ret'],
            'control' => ["/tokens/sec\x01ret"],
            'invalid utf-8' => ['/tokens/%FF'],
            'too long' => ['/tokens/' . str_repeat('a', 1025 - strlen('/tokens/'))],
        ];
    }

    /**
     * @dataProvider rejectedLinks
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('rejectedLinks')]
    public function testRejectsUnsafeHrefsWithoutEchoingThem(string $link): void
    {
        try {
            WpAccessTokenLinkValidator::relativeTarget($link, self::TRY, $this->config());
            $this->fail('Expected rejection.');
        } catch (ArgumentException $exception) {
            $this->assertStringContainsString('token link', $exception->getMessage());
            $this->assertStringNotContainsString('secret', $exception->getMessage());
        }
    }

    public function testRejectsUnsafeLinkData(): void
    {
        foreach (['a/b', 'a%2Fb', '..', 'a?b', 'a#b', 'a b', str_repeat('a', 1025)] as $linkData) {
            try {
                WpAccessTokenLinkValidator::linkDataTarget($linkData, self::TRY, $this->config());
                $this->fail('Expected rejection.');
            } catch (ArgumentException $exception) {
                $this->assertStringContainsString('token link', $exception->getMessage());
            }
        }
    }

    public function testRequiresOfficialServiceOriginAndEnvironment(): void
    {
        foreach ([
            ['https://proxy.example', Environment::TEST],
            [self::LIVE, Environment::TEST],
            [self::TRY . '/base', Environment::TEST],
            [self::TRY, null],
            [self::TRY, 'QA'],
        ] as [$serviceUrl, $environment]) {
            try {
                WpAccessTokenLinkValidator::linkDataTarget('synthetic', $serviceUrl, $this->config($environment));
                $this->fail('Expected rejection.');
            } catch (ArgumentException $exception) {
                $this->assertStringContainsString('token link', $exception->getMessage());
            }
        }
    }
}
