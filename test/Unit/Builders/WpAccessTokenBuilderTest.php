<?php

namespace GlobalPayments\Api\Tests\Unit\Builders;

use GlobalPayments\Api\Builders\WpAccessTokenBuilder;
use GlobalPayments\Api\ConfiguredServices;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\BuilderException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Gateways\GpApiConnector;
use GlobalPayments\Api\ServiceConfigs\Gateways\GpApiConfig;
use GlobalPayments\Api\Services\WpAccessTokenService;
use GlobalPayments\Api\ServicesContainer;
use PHPUnit\Framework\TestCase;

class WpAccessTokenBuilderTest extends TestCase
{
    public function testServiceMethodsSelectOperationAndReferenceForm(): void
    {
        $cases = [
            [WpAccessTokenService::listByNamespace('0'), WpAccessTokenBuilder::LIST, WpAccessTokenBuilder::NAMESPACE],
            [WpAccessTokenService::retrieve('/tokens/a'), WpAccessTokenBuilder::RETRIEVE, WpAccessTokenBuilder::HREF],
            [WpAccessTokenService::retrieveByLinkData('a'), WpAccessTokenBuilder::RETRIEVE,
                WpAccessTokenBuilder::LINK_DATA],
            [WpAccessTokenService::delete('/tokens/a'), WpAccessTokenBuilder::DELETE, WpAccessTokenBuilder::HREF],
            [WpAccessTokenService::deleteByLinkData('a'), WpAccessTokenBuilder::DELETE,
                WpAccessTokenBuilder::LINK_DATA],
        ];
        foreach ($cases as [$builder, $operation, $input]) {
            $this->assertSame($operation, $builder->getOperation());
            $this->assertSame($input, $builder->getInputType());
        }
        $this->assertSame('0', WpAccessTokenService::listByNamespace('0')->getValue());
    }

    public function testMissingAndBlankInputs(): void
    {
        foreach (['listByNamespace', 'retrieve', 'retrieveByLinkData', 'delete', 'deleteByLinkData'] as $method) {
            try {
                WpAccessTokenService::$method(null);
                $this->fail('Expected BuilderException.');
            } catch (BuilderException $exception) {
                $this->assertStringContainsString('Missing required', $exception->getMessage());
            }
            foreach (['', " \t"] as $blank) {
                try {
                    WpAccessTokenService::$method($blank);
                    $this->fail('Expected ArgumentException.');
                } catch (ArgumentException $exception) {
                    $this->assertStringContainsString('must not be blank', $exception->getMessage());
                }
            }
        }
    }

    public function testNamespaceRules(): void
    {
        foreach (['0', 'a', str_repeat('n', 64), 'tenant-1/x~!'] as $valid) {
            $this->assertSame($valid, WpAccessTokenService::listByNamespace($valid)->getValue());
        }
        foreach ([str_repeat('n', 65), '_private', 'a b', 'a&b', 'a<b', "a\x01b", 'café', 'a€'] as $invalid) {
            try {
                WpAccessTokenService::listByNamespace($invalid);
                $this->fail('Expected ArgumentException.');
            } catch (ArgumentException $exception) {
                $this->assertStringStartsWith('namespace', $exception->getMessage());
                $this->assertStringNotContainsString($invalid, $exception->getMessage());
            }
        }
    }

    public function testReferenceLengthLimitWithoutEchoingValue(): void
    {
        $this->assertSame(1024, strlen(WpAccessTokenService::retrieveByLinkData(str_repeat('a', 1024))->getValue()));
        $secret = 'secret' . str_repeat('a', 1019);
        foreach (['retrieve' => 'tokenHref', 'deleteByLinkData' => 'linkData'] as $method => $input) {
            try {
                WpAccessTokenService::$method($secret);
                $this->fail('Expected ArgumentException.');
            } catch (ArgumentException $exception) {
                $this->assertStringStartsWith($input, $exception->getMessage());
                $this->assertStringNotContainsString('secret', $exception->getMessage());
            }
        }
    }

    public function testExecuteRejectsNonAccessGateway(): void
    {
        $services = new ConfiguredServices();
        $services->gatewayConnector = new GpApiConnector(new GpApiConfig());
        $name = 'offline-token-builder-' . uniqid();
        $property = new \ReflectionProperty(ServicesContainer::class, 'configurations');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $configurations = $property->getValue();
        $configurations[$name] = $services;
        $property->setValue(null, $configurations);
        try {
            $this->expectException(UnsupportedTransactionException::class);
            WpAccessTokenService::listByNamespace('ns')->execute($name);
        } finally {
            ServicesContainer::removeConfiguration($name);
        }
    }
}
