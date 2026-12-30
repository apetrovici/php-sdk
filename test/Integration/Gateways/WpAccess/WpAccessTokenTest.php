<?php

namespace GlobalPayments\Api\Tests\Integration\Gateways\WpAccess;

use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\WpAccess\WpAccessToken;
use GlobalPayments\Api\Entities\WpAccess\WpAccessTokenDeleteResult;
use GlobalPayments\Api\Entities\WpAccess\WpAccessTokenList;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\Services\WpAccessTokenService;
use GlobalPayments\Api\ServicesContainer;
use PHPUnit\Framework\TestCase;

/**
 * Try-environment token test. Skipped unless WP_ACCESS_USERNAME,
 * WP_ACCESS_PASSWORD, WP_ACCESS_TOKEN_NAMESPACE and
 * WP_ACCESS_DISPOSABLE_TOKEN_HREF are set. The token identified by
 * WP_ACCESS_DISPOSABLE_TOKEN_HREF is permanently deleted.
 */
class WpAccessTokenTest extends TestCase
{
    private const CONFIG = 'wp-access-token-integration';

    protected function setUp(): void
    {
        foreach (['WP_ACCESS_USERNAME', 'WP_ACCESS_PASSWORD', 'WP_ACCESS_TOKEN_NAMESPACE',
            'WP_ACCESS_DISPOSABLE_TOKEN_HREF'] as $name) {
            if (getenv($name) === false || getenv($name) === '') {
                $this->markTestSkipped('WP Access token integration credentials and disposable token are not set.');
            }
        }
        $config = new WpAccessConfig();
        $config->environment = Environment::TEST;
        $config->username = getenv('WP_ACCESS_USERNAME');
        $config->password = getenv('WP_ACCESS_PASSWORD');
        ServicesContainer::configureService($config, self::CONFIG);
    }

    protected function tearDown(): void
    {
        ServicesContainer::removeConfiguration(self::CONFIG);
    }

    public function testListRetrieveAndDeleteDisposableToken(): void
    {
        $list = WpAccessTokenService::listByNamespace(getenv('WP_ACCESS_TOKEN_NAMESPACE'))->execute(self::CONFIG);
        $this->assertInstanceOf(WpAccessTokenList::class, $list);

        $href = getenv('WP_ACCESS_DISPOSABLE_TOKEN_HREF');
        $token = WpAccessTokenService::retrieve($href)->execute(self::CONFIG);
        $this->assertInstanceOf(WpAccessToken::class, $token);

        $result = WpAccessTokenService::delete($href)->execute(self::CONFIG);
        $this->assertInstanceOf(WpAccessTokenDeleteResult::class, $result);
        $this->assertSame(204, $result->httpStatusCode);
    }
}
