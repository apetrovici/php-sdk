<?php

namespace GlobalPayments\Api\Tests\Unit\Builders;

use GlobalPayments\Api\Builders\WpAccessPaymentQueryBuilder;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Services\WpAccessPaymentQueryService;
use PHPUnit\Framework\TestCase;

class WpAccessPaymentQueryBuilderTest extends TestCase
{
    public function testServiceCreatesDistinctOperations(): void
    {
        $this->assertSame(WpAccessPaymentQueryBuilder::REFERENCE, WpAccessPaymentQueryService::byReference('ref')->getMode());
        $this->assertSame(WpAccessPaymentQueryBuilder::PAYMENT_ID, WpAccessPaymentQueryService::byPaymentId('id')->getMode());
        $this->assertSame(WpAccessPaymentQueryBuilder::ARCHIVE, WpAccessPaymentQueryService::archiveByReference('ref', 'entity')->getMode());
        $this->assertSame(WpAccessPaymentQueryBuilder::NEXT, WpAccessPaymentQueryService::nextPage('/next')->getMode());
    }

    public function testBlankReferenceIsRejected(): void
    {
        $this->expectException(ArgumentException::class);
        $this->expectExceptionMessage('transactionReference');
        WpAccessPaymentQueryService::byReference(' ');
    }

    public function testBlankArchiveEntityIsRejected(): void
    {
        $this->expectException(ArgumentException::class);
        $this->expectExceptionMessage('entityReference');
        WpAccessPaymentQueryService::archiveByReference('ref', ' ');
    }

    public function testInvalidModeIsRejected(): void
    {
        $this->expectException(UnsupportedTransactionException::class);
        new WpAccessPaymentQueryBuilder('unknown', 'ref');
    }
}
