<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Automation\Notification;

use Magento\Framework\Escaper;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Service\Automation\Notification\MarkdownEmail;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MarkdownEmailTest extends TestCase
{
    private MarkdownEmail $email;

    protected function setUp(): void
    {
        $this->email = new MarkdownEmail(new Escaper(), new Json());
    }

    #[Test]
    public function itTurnsParagraphsHeadingsListsAndBoldIntoHtml(): void
    {
        $html = $this->email->toHtml("## Revenue\n\nRevenue was **€1,234**.\n\n- Bags\n- Tees");

        self::assertSame("<h3>Revenue</h3>\n<p>Revenue was <strong>€1,234</strong>.</p>\n<ul><li>Bags</li><li>Tees</li></ul>", $html);
    }

    #[Test]
    public function itEscapesHtmlTheModelWrote(): void
    {
        self::assertSame('<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>', $this->email->toHtml('<script>alert(1)</script>'));
    }

    #[Test]
    public function itTurnsATableWidgetIntoAnHtmlTable(): void
    {
        $html = $this->email->toHtml("```mago\n" . '{"type":"table","columns":[{"key":"sku","label":"SKU"},{"key":"qty","label":"Qty"}],'
            . '"rows":[{"sku":"WJ02","qty":{"text":"3","strong":true}}]}' . "\n```");

        self::assertStringContainsString('>SKU</th>', $html);
        self::assertStringContainsString('>WJ02</td>', $html);
        self::assertStringContainsString('>3</td>', $html);
    }

    #[Test]
    public function itShowsTheDirectionOfAChange(): void
    {
        $html = $this->email->toHtml("```mago\n" . '{"type":"stat","label":"Revenue","value":"€1,572","delta":{"value":"5.7%","direction":"down","suffix":"vs last week"}}' . "\n```");

        self::assertSame('<p>Revenue: <strong>€1,572</strong> (▼ 5.7% vs last week)</p>', $html);
    }

    #[Test]
    public function itLeavesOutWidgetsAnEmailCannotShowAndBrokenOnes(): void
    {
        self::assertSame('', $this->email->toHtml("```mago\n" . '{"type":"choices","options":[{"label":"A"}]}' . "\n```"));
        self::assertSame('', $this->email->toHtml("```mago\n{not json\n```"));
    }

    #[Test]
    public function itOnlyLinksWebAddresses(): void
    {
        self::assertSame(
            '<p><a href="https://shop.test/x">shop</a> and [click](javascript:alert(1))</p>',
            $this->email->toHtml('[shop](https://shop.test/x) and [click](javascript:alert(1))')
        );
    }
}
