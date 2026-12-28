<?php

namespace GlobalPayments\Api\Tests\Unit\Builders;

use GlobalPayments\Api\Builders\RequestBuilder\RequestBuilderFactory;
use GlobalPayments\Api\Builders\RequestBuilder\WpAccess\WpAccessRefundRequestBuilder;
use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\Enums\GatewayProvider;
use GlobalPayments\Api\Entities\Enums\TransactionModifier;
use GlobalPayments\Api\Entities\Enums\TransactionType;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Entities\WpAccess\WpAccessTransaction;
use GlobalPayments\Api\Entities\WpAccess\WpAccessTransactionSummary;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use PHPUnit\Framework\TestCase;

class WpAccessRefundBuilderTest extends TestCase
{
    private function payment(): WpAccessTransaction
    {
        $summary = new WpAccessTransactionSummary();
        $summary->links = [
            'cardPayments:refund' => ['href' => '/payments/settlements/refunds/full/selected'],
            'cardPayments:partialRefund' => ['href' => '/payments/settlements/refunds/partials/selected'],
        ];
        return WpAccessTransaction::fromQuerySummary($summary);
    }

    private function request($builder)
    {
        $config = new WpAccessConfig();
        $config->environment = Environment::TEST;
        $requestBuilder = (new RequestBuilderFactory())->getRequestBuilder($builder, GatewayProvider::WP_ACCESS);
        $this->assertInstanceOf(WpAccessRefundRequestBuilder::class, $requestBuilder);
        return $requestBuilder->buildRequest($builder, $config);
    }

    private function assertRejected(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Invalid refund input was accepted.');
        } catch (ArgumentException | UnsupportedTransactionException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
    }

    public function testFullBodyAndSelectedLinkAreCopied(): void
    {
        $payment = $this->payment();
        $builder = $payment->refund();
        $payment->links['cardPayments:refund']['href'] = '/payments/settlements/refunds/full/other';
        $request = $this->request($builder);
        $this->assertSame('/payments/settlements/refunds/full/selected', $request->endpoint);
        $this->assertSame('POST', $request->httpVerb);
        $this->assertSame('', $request->requestBody);
        $this->assertNull($request->queryParams);
        $this->assertSame(['Accept' => 'application/vnd.worldpay.payments-v7+json'], $request->headers);
        $request = $this->request($this->payment()->refund()->withReference('référence'));
        $this->assertSame(['reference' => 'référence'], json_decode($request->requestBody, true));
    }

    public function testPartialSerializesExplicitMinorUnitsCurrencyAndReference(): void
    {
        foreach (['JPY', 'GBP', 'KWD'] as $currency) {
            foreach ([1, PHP_INT_MAX] as $amount) {
                $request = $this->request(
                    $this->payment()->partialRefund($amount)->withCurrency($currency)->withReference('ref')
                );
                $this->assertSame('/payments/settlements/refunds/partials/selected', $request->endpoint);
                $this->assertSame([
                    'reference' => 'ref',
                    'value' => ['amount' => $amount, 'currency' => $currency],
                ], json_decode($request->requestBody, true));
                $this->assertNull($request->queryParams);
            }
        }
    }

    public function testAmountsAndUnsupportedInputsAreRejected(): void
    {
        foreach ([1, '1', 1.0, true, false, 0, -1] as $amount) {
            $this->assertRejected(function () use ($amount) {
                $this->payment()->refund($amount);
            });
        }
        foreach (['1', 1.0, true, false, null, 0, -1, PHP_INT_MIN] as $amount) {
            $this->assertRejected(function () use ($amount) {
                $this->payment()->partialRefund($amount);
            });
        }
        foreach (['withAmount', 'withIdempotencyKey'] as $method) {
            $this->assertRejected(function () use ($method) {
                $this->payment()->refund()->$method('1');
            });
        }
        foreach ([
            'amount' => '1', 'idempotencyKey' => 'key', 'transactionType' => TransactionType::CAPTURE,
            'transactionModifier' => TransactionModifier::INCREMENTAL, 'currency' => 'GBP',
            'supplementaryData' => ['test' => 'value'],
        ] as $field => $value) {
            $builder = $this->payment()->refund();
            $builder->$field = $value;
            $this->assertRejected(function () use ($builder) {
                $this->request($builder);
            });
        }
    }

    public function testLinksCurrencyAndReferenceAreRequiredWhereApplicable(): void
    {
        $summary = new WpAccessTransactionSummary();
        $summary->links = ['payments:refund' => ['href' => '/payments/settlements/refunds/full/selected']];
        $this->assertRejected(function () use ($summary) {
            $this->request(WpAccessTransaction::fromQuerySummary($summary)->refund());
        });
        $this->assertRejected(function () use ($summary) {
            $this->request(WpAccessTransaction::fromQuerySummary($summary)->partialRefund(1)
                ->withCurrency('GBP')->withReference('ref'));
        });
        foreach ([null, '', 'gbp', 'GB', 'GBPP', 'GB1'] as $currency) {
            $this->assertRejected(function () use ($currency) {
                $builder = $this->payment()->partialRefund(1)->withReference('ref');
                $builder->currency = $currency;
                $this->request($builder);
            });
        }
        foreach ([null, '', str_repeat('é', 129), "\xff"] as $reference) {
            $this->assertRejected(function () use ($reference) {
                $builder = $this->payment()->partialRefund(1)->withCurrency('GBP');
                $builder->reference = $reference;
                $this->request($builder);
            });
        }
        foreach (['', str_repeat('é', 129), "\xff"] as $reference) {
            $this->assertRejected(function () use ($reference) {
                $builder = $this->payment()->refund();
                $builder->reference = $reference;
                $this->request($builder);
            });
        }
        foreach (['é', str_repeat('é', 128)] as $reference) {
            $request = $this->request(
                $this->payment()->partialRefund(1)->withCurrency('GBP')->withReference($reference)
            );
            $this->assertSame($reference, json_decode($request->requestBody, true)['reference']);
        }
    }
}
