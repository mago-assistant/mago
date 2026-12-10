<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Model\Ai;

use MagoAssistant\Mago\Model\Ai\PromptRequestContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class PromptRequestContextTest extends TestCase
{
    #[Test]
    public function aModuleReadsItsOwnNamespace(): void
    {
        $context = new PromptRequestContext();
        $context->set(['projects' => ['project_id' => 5], 'other' => ['x' => 'y']]);

        self::assertSame(['project_id' => 5], $context->get('projects'));
        self::assertSame(['x' => 'y'], $context->get('other'));
    }

    #[Test]
    public function anUnknownNamespaceIsEmpty(): void
    {
        $context = new PromptRequestContext();
        $context->set(['projects' => ['project_id' => 5]]);

        self::assertSame([], $context->get('nobody'));
    }

    #[Test]
    public function beforeAnythingIsSetEverythingIsEmpty(): void
    {
        self::assertSame([], (new PromptRequestContext())->get('projects'));
    }

    #[Test]
    public function setReplacesWhatWasThereBefore(): void
    {
        $context = new PromptRequestContext();
        $context->set(['projects' => ['project_id' => 5]]);
        $context->set(null);

        self::assertSame([], $context->get('projects'));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function notAnObjectOfNamespaces(): array
    {
        return [
            'null' => [null],
            'a string' => ['projects'],
            'a number' => [5],
            'a list' => [[['project_id' => 5]]],
            'empty' => [[]],
        ];
    }

    #[Test]
    #[DataProvider('notAnObjectOfNamespaces')]
    public function aPayloadThatIsNotAnObjectIsIgnored(mixed $raw): void
    {
        $context = new PromptRequestContext();
        $context->set($raw);

        self::assertSame([], $context->get('projects'));
        self::assertSame([], $context->get('0'));
    }

    #[Test]
    public function aNamespaceHoldsAnObjectNotAScalarOrAList(): void
    {
        $context = new PromptRequestContext();
        $context->set(['a' => 'text', 'b' => 5, 'c' => [1, 2], 'd' => ['k' => 1]]);

        self::assertSame([], $context->get('a'));
        self::assertSame([], $context->get('b'));
        self::assertSame([], $context->get('c'));
        self::assertSame(['k' => 1], $context->get('d'));
    }

    #[Test]
    public function namespacesAndKeysNeedAPlainName(): void
    {
        $context = new PromptRequestContext();
        $context->set([
            'good_name' => ['ok' => 1, "bad\nkey" => 2, '' => 3, '9lives' => 4],
            "bad\nname" => ['x' => 1],
            '1abc' => ['x' => 1],
            str_repeat('a', 65) => ['x' => 1],
        ]);

        self::assertSame(['ok' => 1], $context->get('good_name'));
        self::assertSame([], $context->get("bad\nname"));
        self::assertSame([], $context->get('1abc'));
        self::assertSame([], $context->get(str_repeat('a', 65)));
    }

    #[Test]
    public function longStringsAreCut(): void
    {
        $context = new PromptRequestContext();
        $context->set(['m' => ['text' => str_repeat('é', 5000)]]);

        self::assertSame(PromptRequestContext::MAX_STRING, mb_strlen($context->get('m')['text']));
    }

    #[Test]
    public function onlyScalarsAndNullSurvive(): void
    {
        $context = new PromptRequestContext();
        $context->set(['m' => ['i' => 1, 'f' => 1.5, 'b' => true, 'n' => null, 's' => 'x', 'o' => new \stdClass()]]);

        self::assertSame(['i' => 1, 'f' => 1.5, 'b' => true, 'n' => null, 's' => 'x'], $context->get('m'));
    }

    #[Test]
    public function nestingStopsAtTheDepthLimit(): void
    {
        $context = new PromptRequestContext();
        $context->set(['m' => ['one' => ['two' => ['three' => ['four' => 1]], 'keep' => 1]]]);

        // namespace body is depth 1; one is 2; two is 3; three would be 4 and is dropped
        self::assertSame(['one' => ['two' => [], 'keep' => 1]], $context->get('m'));
    }

    #[Test]
    public function anArrayKeepsAtMostTheItemLimit(): void
    {
        $context = new PromptRequestContext();
        $context->set(['m' => ['ids' => ['x' => range(1, 500)]]]);

        self::assertCount(PromptRequestContext::MAX_ITEMS, $context->get('m')['ids']['x']);
    }

    #[Test]
    public function atMostTheNamespaceLimitIsKept(): void
    {
        $raw = [];
        for ($i = 0; $i < 40; $i++) {
            $raw['ns' . $i] = ['x' => 1];
        }
        $context = new PromptRequestContext();
        $context->set($raw);

        self::assertSame(['x' => 1], $context->get('ns19'));
        self::assertSame([], $context->get('ns20'));
    }

    #[Test]
    public function aPayloadStillTooBigAfterCleaningIsDropped(): void
    {
        $raw = [];
        for ($i = 0; $i < PromptRequestContext::MAX_NAMESPACES; $i++) {
            $entry = [];
            for ($j = 0; $j < PromptRequestContext::MAX_ITEMS; $j++) {
                $entry['k' . $j] = str_repeat('x', PromptRequestContext::MAX_STRING);
            }
            $raw['ns' . $i] = $entry;
        }
        $context = new PromptRequestContext();
        $context->set($raw);

        self::assertSame([], $context->get('ns0'));
    }
}
