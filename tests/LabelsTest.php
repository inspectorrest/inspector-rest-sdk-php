<?php

declare(strict_types=1);

namespace InspectorRest\Tests;

use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\Response;
use InspectorRest\Labels;
use InspectorRest\Tests\Support\SdkTestCase;

final class LabelsTest extends SdkTestCase
{
    public function testNormalizeKeepsStringsAndDropsEmptyAndUnconvertibleValues(): void
    {
        $stringable = new class () {
            public function __toString(): string
            {
                return 'str';
            }
        };

        $this->assertSame(
            ['a' => '1', 'c' => 'true', 'd' => 'false', 'e' => 'str', 'f' => '0'],
            Labels::normalize(['a' => 1, 'b' => '', 'n' => null, 'c' => true, 'd' => false, 'e' => $stringable, 'o' => new \stdClass(), 'arr' => [1], 'f' => 0]),
        );
    }

    public function testNestedContextsInnerWins(): void
    {
        Labels::with(['a' => 'outer', 'b' => 'outer'], function (): void {
            Labels::with(['a' => 'inner'], function (): void {
                $this->assertSame(['a' => 'inner', 'b' => 'outer'], Labels::current());
            });
            $this->assertSame(['a' => 'outer', 'b' => 'outer'], Labels::current());
        });
        $this->assertSame([], Labels::current());
    }

    public function testContextIsRestoredWhenTheCallbackThrows(): void
    {
        try {
            Labels::with(['a' => '1'], static function (): void {
                throw new \RuntimeException('x');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame([], Labels::current());
    }

    public function testMergeOrderRuntimeConfigContextRequest(): void
    {
        $inspector = $this->inspector(['labels' => ['k' => 'config', 'only_config' => 'c', 'server_host' => 'config-host']]);
        $client = $this->client($inspector, [new Response(200)], ['labels' => ['k' => 'middleware', 'mw' => 'm']]);

        Labels::with(['k' => 'context', 'ctx' => 'x', 'mw' => 'context-wins'], function () use ($client): void {
            $client->get('https://api.test/x', ['inspector_labels' => ['k' => 'request']]);
        });
        $inspector->close();

        $labels = $this->firstRecord()['labels'];
        $this->assertSame('request', $labels['k']);
        $this->assertSame('c', $labels['only_config']);
        $this->assertSame('x', $labels['ctx']);
        $this->assertSame('context-wins', $labels['mw'], 'middleware option < context');
        $this->assertSame('config-host', $labels['server_host'], 'config labels override the runtime identity');
    }

    public function testRuntimeIdentityLabelsAreAdded(): void
    {
        $inspector = $this->inspector();
        $this->lifecycle($inspector, 'a');
        $inspector->close();

        $labels = $this->firstRecord()['labels'];
        $this->assertSame(gethostname(), $labels['server_host']);
        $this->assertSame('inspector-rest/sdk', $labels['app_package'], 'the package of the code that created the inspector');
    }

    public function testContextIsCapturedWhenTheRequestStartsEvenIfItSettlesLater(): void
    {
        $inspector = $this->inspector();
        $client = $this->client($inspector, [new Response(200), new Response(200)]);

        $promises = [];
        Labels::with(['tenant' => 'a'], function () use ($client, &$promises): void {
            $promises[] = $client->getAsync('https://api.test/a');
        });
        Labels::with(['tenant' => 'b'], function () use ($client, &$promises): void {
            $promises[] = $client->getAsync('https://api.test/b');
        });
        Utils::settle($promises)->wait();
        $inspector->close();

        $byUrl = array_column($this->sender->records(), 'labels', 'url');
        $this->assertSame('a', $byUrl['https://api.test/a']['tenant']);
        $this->assertSame('b', $byUrl['https://api.test/b']['tenant']);
    }

    public function testObjectLabelValuesNeverReachTheCaller(): void
    {
        $inspector = $this->inspector(['labels' => ['bad' => new \stdClass(), 'good' => 'g']]);
        $client = $this->client($inspector, [new Response(200)]);

        $response = Labels::with(['obj' => new \ArrayObject([1]), 'arr' => ['x']], fn () => $client->get('https://api.test/x', ['inspector_labels' => ['n' => 5]]));
        $this->assertSame(200, $response->getStatusCode());

        $inspector->close();
        $labels = $this->firstRecord()['labels'];
        $this->assertSame('g', $labels['good']);
        $this->assertSame('5', $labels['n']);
        $this->assertArrayNotHasKey('bad', $labels);
        $this->assertArrayNotHasKey('obj', $labels);
        $this->assertArrayNotHasKey('arr', $labels);
    }
}
