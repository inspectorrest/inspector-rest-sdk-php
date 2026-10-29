<?php

declare(strict_types=1);

namespace InspectorRest\Tests;

use InspectorRest\ErrorSerializer;
use InspectorRest\HttpError;
use InspectorRest\Tests\Support\SdkTestCase;

final class ErrorSerializerTest extends SdkTestCase
{
    public function testThrowablesKeepNameMessageCodeAndStack(): void
    {
        $error = ErrorSerializer::serialize(new \RuntimeException('boom', 7));

        $this->assertSame('RuntimeException', $error['name']);
        $this->assertSame('boom', $error['message']);
        $this->assertSame(7, $error['code']);
        $this->assertIsString($error['stack']);
        $this->assertArrayNotHasKey('cause', $error);
    }

    public function testThePreviousChainBecomesTheCauseChain(): void
    {
        $error = ErrorSerializer::serialize(new \RuntimeException('outer', 0, new \LogicException('middle', 0, new \InvalidArgumentException('root', 0))));

        $this->assertSame('middle', $error['cause']['message']);
        $this->assertSame('root', $error['cause']['cause']['message']);
        $this->assertSame('InvalidArgumentException', $error['cause']['cause']['name']);
        $this->assertArrayNotHasKey('cause', $error['cause']['cause']);
    }

    public function testCauseChainIsDepthLimited(): void
    {
        $error = new \RuntimeException('level 0');
        for ($i = 1; $i <= 12; $i++) {
            $error = new \RuntimeException('level ' . $i, 0, $error);
        }

        $depth = 0;
        $node = ErrorSerializer::serialize($error);
        while (isset($node['cause'])) {
            $node = $node['cause'];
            $depth++;
        }
        $this->assertSame(5, $depth);
    }

    public function testHttpErrorsAreNamedHttpErrorAndCarryTheStatus(): void
    {
        $error = ErrorSerializer::serialize(new HttpError(503, 'Service Unavailable'));

        $this->assertSame('HttpError', $error['name']);
        $this->assertSame('HTTP 503 Service Unavailable', $error['message']);
        $this->assertSame(503, $error['status']);
        $this->assertArrayNotHasKey('stack', $error);
    }

    public function testNonThrowableValues(): void
    {
        $this->assertNull(ErrorSerializer::serialize(null));
        $this->assertSame(['message' => 'text'], ErrorSerializer::serialize('text'));
        $this->assertSame(['message' => '{"a":1}'], ErrorSerializer::serialize(['a' => 1]));
    }

    public function testStringCodesAreKept(): void
    {
        $error = new class ('db', 0) extends \RuntimeException {
            public function __construct(string $message, int $code)
            {
                parent::__construct($message, $code);
                $this->code = '23000';
            }
        };

        $this->assertSame('23000', ErrorSerializer::serialize($error)['code']);
    }

    public function testErrorDetailsAreAddedAndAThrowingHookIsIgnored(): void
    {
        $inspector = $this->inspector(['error_details' => static fn (mixed $e): array => ['m' => $e->getMessage()]]);
        $inspector->onRequest(['request_id' => 'a', 'method' => 'GET', 'url' => 'https://x.test', 'headers' => []]);
        $inspector->onError(['request_id' => 'a', 'phase' => 'domain', 'error' => new \RuntimeException('e')]);
        $inspector->onSettled(['request_id' => 'a', 'outcome' => 'error']);
        $inspector->close();
        $this->assertSame(['m' => 'e'], $this->firstRecord()['error']['details']);

        $this->sender->calls = [];
        $throwing = $this->inspector(['error_details' => static function (): never {
            throw new \RuntimeException('hook');
        }]);
        $throwing->onRequest(['request_id' => 'b', 'method' => 'GET', 'url' => 'https://x.test', 'headers' => []]);
        $throwing->onError(['request_id' => 'b', 'phase' => 'domain', 'error' => new \RuntimeException('e')]);
        $throwing->onSettled(['request_id' => 'b', 'outcome' => 'error']);
        $throwing->close();
        $error = $this->firstRecord()['error'];
        $this->assertSame('e', $error['message']);
        $this->assertArrayNotHasKey('details', $error);
    }
}
