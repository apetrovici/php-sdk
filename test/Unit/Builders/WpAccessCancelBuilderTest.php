<?php

namespace GlobalPayments\Api\Tests\Unit\Builders;

use GlobalPayments\Api\Builders\WpAccessCancelBuilder;
use GlobalPayments\Api\Entities\Enums\TransactionModifier;
use GlobalPayments\Api\Entities\Enums\TransactionType;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Entities\WpAccess\WpAccessTransaction;
use PHPUnit\Framework\TestCase;

class WpAccessCancelBuilderTest extends TestCase
{
    private function payment(): WpAccessTransaction
    {
        $payment = new WpAccessTransaction();
        $payment->links = ['cardPayments:cancel' => ['href' => '/payments/authorizations/cancellations/selected']];
        return $payment;
    }

    private function assertRejected(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Invalid cancellation input was accepted.');
        } catch (ArgumentException | UnsupportedTransactionException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
    }

    public function testSelectedLinkIsCopiedWithoutAnId(): void
    {
        $payment = $this->payment();
        $builder = $payment->void();
        $payment->links['cardPayments:cancel']['href'] = '/payments/authorizations/cancellations/other';
        $this->assertInstanceOf(WpAccessCancelBuilder::class, $builder);
        $this->assertSame('/payments/authorizations/cancellations/selected', $builder->getActionLink());
        $builder->validateCancel();
    }

    public function testAmountsAndUnsupportedInputsAreRejected(): void
    {
        foreach ([0, 1, -1, '1', 1.0, true, false] as $amount) {
            $this->assertRejected(function () use ($amount) {
                $this->payment()->void($amount);
            });
        }
        foreach ([null, 1] as $amount) {
            $this->assertRejected(function () use ($amount) {
                $this->payment()->void()->withAmount($amount);
            });
        }
        $this->assertRejected(function () {
            $this->payment()->void()->withIdempotencyKey('key');
        });
        $this->assertRejected(function () {
            $this->payment()->void()->withMultiCapture();
        });
        foreach ([
            'amount' => '1', 'idempotencyKey' => 'key', 'transactionType' => TransactionType::CAPTURE,
            'transactionModifier' => TransactionModifier::INCREMENTAL, 'currency' => 'GBP',
            'supplementaryData' => ['test' => 'value'], 'clientTransactionId' => 'id',
        ] as $field => $value) {
            $builder = $this->payment()->void();
            $builder->$field = $value;
            $this->assertRejected(function () use ($builder) {
                $builder->validateCancel();
            });
        }
    }

    public function testMissingOrWrongLinkAndReferenceBounds(): void
    {
        foreach ([null, [], ['cardPayments:partialCancel' => ['href' => '/example']],
            ['cardPayments:cancel' => ['href' => '']]] as $links) {
            $payment = $this->payment();
            $payment->links = $links;
            $this->assertRejected(function () use ($payment) {
                $payment->void()->validateCancel();
            });
        }
        foreach (['', str_repeat('é', 129), "\xff"] as $reference) {
            $this->assertRejected(function () use ($reference) {
                $this->payment()->void()->withReference($reference)->validateCancel();
            });
        }
        foreach ([null, 'é', str_repeat('é', 128)] as $reference) {
            $builder = $this->payment()->void();
            $builder->reference = $reference;
            $builder->validateCancel();
            $this->assertSame($reference, $builder->reference);
        }
    }
}
