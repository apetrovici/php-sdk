<?php

namespace GlobalPayments\Api\Tests\Unit\Builders;

use GlobalPayments\Api\Builders\RequestBuilder\WpAccess\WpAccessCaptureRequestBuilder;
use GlobalPayments\Api\Builders\WpAccessCaptureBuilder;
use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\Enums\TransactionModifier;
use GlobalPayments\Api\Entities\Enums\TransactionType;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Entities\WpAccess\WpAccessTransaction;
use GlobalPayments\Api\Entities\WpAccess\WpAccessTransactionSummary;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use PHPUnit\Framework\TestCase;

class WpAccessCaptureBuilderTest extends TestCase
{
    private function payment(): WpAccessTransaction
    {
        $summary = new WpAccessTransactionSummary();
        $summary->links = [
            'cardPayments:settle' => ['href' => '/payments/settlements/full/selected'],
            'cardPayments:partialSettle' => ['href' => '/payments/settlements/partials/selected'],
        ];
        return WpAccessTransaction::fromQuerySummary($summary);
    }

    private function request(WpAccessCaptureBuilder $builder)
    {
        $config = new WpAccessConfig();
        $config->environment = Environment::TEST;
        return (new WpAccessCaptureRequestBuilder())->buildRequest($builder, $config);
    }

    private function assertRejected(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Invalid capture input was accepted.');
        } catch (ArgumentException | UnsupportedTransactionException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
    }

    public function testSelectedLinksWorkWithoutPaymentIdAndAreCopied(): void
    {
        $payment = $this->payment();
        $this->assertNull($payment->transactionId);
        $builder = $payment->capture();
        $payment->links['cardPayments:settle']['href'] = '/payments/settlements/full/other';
        $request = $this->request($builder);
        $this->assertSame('/payments/settlements/full/selected', $request->endpoint);
        $this->assertSame('POST', $request->httpVerb);
        $this->assertSame('', $request->requestBody);
        $this->assertNull($request->queryParams);
        $this->assertSame(
            ['Accept' => 'application/vnd.worldpay.payments-v7+json'],
            $request->headers
        );
    }

    public function testPartialSerializesExplicitMinorUnitsCurrencyAndReferenceOnly(): void
    {
        foreach (['JPY', 'GBP', 'KWD'] as $currency) {
            foreach ([1, PHP_INT_MAX] as $amount) {
                $request = $this->request(
                    $this->payment()->partialCapture($amount)->withCurrency($currency)->withReference('référence')
                );
                $this->assertSame('/payments/settlements/partials/selected', $request->endpoint);
                $this->assertSame([
                    'reference' => 'référence',
                    'value' => ['amount' => $amount, 'currency' => $currency],
                ], json_decode($request->requestBody, true));
                $this->assertIsInt(json_decode($request->requestBody, true)['value']['amount']);
                $this->assertNull($request->queryParams);
            }
        }
    }

    public function testFullAndPartialAmountsAreStrict(): void
    {
        foreach ([1, '1', 1.0, true, false, 0, -1] as $amount) {
            $this->assertRejected(function () use ($amount) {
                $this->payment()->capture($amount);
            });
        }
        foreach (['1', 1.0, true, false, null, 0, -1, PHP_INT_MIN] as $amount) {
            $this->assertRejected(function () use ($amount) {
                $this->payment()->partialCapture($amount);
            });
        }
        $this->assertRejected(function () {
            $this->payment()->capture()->withAmount(1);
        });
        $this->assertRejected(function () {
            $this->payment()->partialCapture(1)->withAmount(1);
        });
    }

    public function testMissingOrWrongLinksAreRejected(): void
    {
        $summary = new WpAccessTransactionSummary();
        $summary->transactionId = 'synthetic-id';
        $summary->links = ['cardPayments:settle' => ['href' => '/payments/settlements/full/selected']];
        $payment = WpAccessTransaction::fromQuerySummary($summary);
        $this->assertSame('synthetic-id', $payment->transactionId);
        $this->assertRejected(function () use ($payment) {
            $this->request($payment->partialCapture(1)->withCurrency('GBP')->withReference('ref'));
        });
        $summary->links = ['payments:settle' => ['href' => '/payments/settlements/full/selected']];
        $this->assertRejected(function () use ($summary) {
            $this->request(WpAccessTransaction::fromQuerySummary($summary)->capture());
        });
    }

    public function testUnsupportedAndMutatedBuilderInputsAreRejected(): void
    {
        $this->assertRejected(function () {
            $this->payment()->capture()->withMultiCapture();
        });
        $this->assertRejected(function () {
            $this->payment()->capture()->withIdempotencyKey('key');
        });
        foreach ([
            'amount' => '1', 'multiCapture' => true, 'multiCaptureSequence' => 1,
            'multiCapturePaymentCount' => 1, 'idempotencyKey' => 'key', 'clientTransactionId' => 'ref',
            'transactionType' => TransactionType::REFUND, 'transactionModifier' => TransactionModifier::INCREMENTAL,
            'currency' => 'GBP', 'reference' => 'ref', 'supplementaryData' => ['test' => 'value'],
        ] as $field => $value) {
            $builder = $this->payment()->capture();
            $builder->$field = $value;
            $this->assertRejected(function () use ($builder) {
                $this->request($builder);
            });
        }
    }

    public function testEveryOtherInheritedPublicInputIsRejected(): void
    {
        $reflection = new \ReflectionClass(WpAccessCaptureBuilder::class);
        $separatelyTested = ['transactionType', 'transactionModifier', 'currency', 'reference', 'supplementaryData'];
        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $field = $property->getName();
            if ($property->isStatic() || in_array($field, $separatelyTested, true)) {
                continue;
            }
            $type = $property->getType();
            $types = $type instanceof \ReflectionUnionType ? $type->getTypes() : [$type];
            $name = $types[0] instanceof \ReflectionNamedType ? $types[0]->getName() : '';
            switch ($name) {
                case 'string':
                case 'mixed':
                    $value = 'unsupported';
                    break;
                case 'int':
                    $value = 1;
                    break;
                case 'float':
                    $value = 1.0;
                    break;
                case 'bool':
                    $value = true;
                    break;
                case 'array':
                    $value = [];
                    break;
                default:
                    $this->fail('Add a synthetic value for inherited input ' . $field . '.');
            }
            $builder = $this->payment()->capture();
            $builder->$field = $value;
            $this->assertRejected(function () use ($builder) {
                $this->request($builder);
            });
        }
    }

    public function testPartialCurrencyAndReferenceValidation(): void
    {
        foreach ([null, '', 'gbp', 'GB', 'GBPP', 'GB1'] as $currency) {
            $this->assertRejected(function () use ($currency) {
                $builder = $this->payment()->partialCapture(1)->withReference('ref');
                $builder->currency = $currency;
                $this->request($builder);
            });
        }
        foreach ([null, '', str_repeat('é', 129), "\xff"] as $reference) {
            $this->assertRejected(function () use ($reference) {
                $builder = $this->payment()->partialCapture(1)->withCurrency('GBP');
                $builder->reference = $reference;
                $this->request($builder);
            });
        }
        foreach (['é', str_repeat('é', 128)] as $reference) {
            $request = $this->request(
                $this->payment()->partialCapture(1)->withCurrency('GBP')->withReference($reference)
            );
            $this->assertSame($reference, json_decode($request->requestBody, true)['reference']);
        }
    }
}
