<?php

namespace GlobalPayments\Api\Tests\Unit\Mapping;

use GlobalPayments\Api\Entities\Exceptions\MessageException;
use GlobalPayments\Api\Mapping\WpAccessMapping;
use PHPUnit\Framework\TestCase;

class WpAccessCaptureMappingTest extends TestCase
{
    public function testEmptyAndObjectResponsesAreAcceptedWithoutStaleData(): void
    {
        foreach (['', '{}'] as $body) {
            $result = WpAccessMapping::mapCaptureResponse($body, ['wp-correlationid' => 'example']);
            $this->assertSame(202, $result->httpStatusCode);
            $this->assertNull($result->transactionId);
            $this->assertNull($result->commandId);
            $this->assertNull($result->links);
            $this->assertSame('example', $result->responseHeaders['wp-correlationid']);
        }
    }

    public function testReturnedIdsAndAllLinkRelationsArePreserved(): void
    {
        $body = '{"paymentId":"p","commandId":"c","_links":{' .
            '"curies":[{"name":"cardPayments","href":"example"}],' .
            '"unknown:relation":{"href":"/example"}}}';
        $result = WpAccessMapping::mapCaptureResponse($body, []);
        $this->assertSame('p', $result->transactionId);
        $this->assertSame('c', $result->commandId);
        $this->assertSame('cardPayments', $result->links['curies'][0]['name']);
        $this->assertSame('/example', $result->links['unknown:relation']['href']);
    }

    public function testMalformedAndWrongTypeResponsesRetainRawBody(): void
    {
        foreach ([' ', '{', '[]', 'null', '{"paymentId":null}', '{"paymentId":1}',
            '{"commandId":[]}', '{"_links":[]}', '{"_links":null}'] as $body) {
            try {
                WpAccessMapping::mapCaptureResponse($body, []);
                $this->fail('Invalid accepted response was mapped.');
            } catch (MessageException $exception) {
                $this->assertSame($body, $exception->rawResponse);
                $this->assertStringContainsString('202', $exception->getMessage());
                if ($body !== ' ') {
                    $this->assertStringNotContainsString($body, $exception->getMessage());
                }
            }
        }
    }
}
