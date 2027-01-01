<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Form;

use MagoAssistant\Mago\Block\Adminhtml\ChatPanel;
use MagoAssistant\Mago\Service\Form\FormPolicy;
use MagoAssistant\Mago\Service\Form\PageContextNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PageContextNormalizerTest extends TestCase
{
    #[Test]
    public function itCarriesTheBrowsersTruncationFlagThrough(): void
    {
        $context = $this->normalize(['truncated' => ['fields' => true]]);

        $this->assertTrue($context->isFieldListTruncated);
    }

    #[Test]
    public function itTreatsAnUntruncatedSnapshotAsComplete(): void
    {
        $context = $this->normalize(['truncated' => ['fields' => false]]);

        $this->assertFalse($context->isFieldListTruncated);
    }

    /**
     * An older browser build, or a payload from anywhere else, simply has no flag. That must read
     * as "not truncated" rather than throwing or defaulting to a warning on every turn.
     */
    #[Test]
    public function itTreatsAMissingTruncationFlagAsComplete(): void
    {
        $context = $this->normalize([]);

        $this->assertFalse($context->isFieldListTruncated);
    }

    #[Test]
    public function itIgnoresATruncationFlagThatIsNotTheExpectedShape(): void
    {
        $context = $this->normalize(['truncated' => 'yes']);

        $this->assertFalse($context->isFieldListTruncated);
    }

    #[Test]
    public function itOnlyTreatsABooleanTrueAsTruncated(): void
    {
        $context = $this->normalize(['truncated' => ['fields' => 'true']]);

        $this->assertFalse($context->isFieldListTruncated);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function salesDocumentRoutes(): array
    {
        return [
            'invoice' => ['/admin/sales/invoice/view/invoice_id/3/'],
            'shipment' => ['/admin/admin/order_shipment/new/order_id/5/'],
            'credit memo' => ['/admin/sales/creditmemo/view/creditmemo_id/6/'],
        ];
    }

    /**
     * A tampered request that sends a snapshot from a sales document page anyway, without the
     * browser's own "denied" flag, so only the server's re-check stands between it and the model.
     */
    #[Test]
    #[DataProvider('salesDocumentRoutes')]
    public function itRefusesASnapshotFromASalesDocumentPage(string $route): void
    {
        $normalizer = new PageContextNormalizer(new FormPolicy());
        $payload = [
            'hasForm' => true,
            'route' => $route,
            'namespace' => 'vendor_document_form',
            'entityType' => 'vendor_document',
            'entityId' => '3',
            'fields' => [],
        ];

        $context = $normalizer->normalize($payload);

        $this->assertNull($context);
        $this->assertTrue($normalizer->isDenied($payload));
    }

    /**
     * form-bridge.js already sends null for a hidden field's value; this is the server's own check
     * for a client that did not. No action serves a hidden value (describe_form does not list the
     * field, read_fields answers "not a field", write_fields refuses it), so the snapshot should
     * not carry one either.
     */
    #[Test]
    public function itDropsTheValueOfAHiddenField(): void
    {
        $context = $this->normalize(['fields' => [
            [
                'path' => 'page_id',
                'label' => '',
                'type' => 'hidden',
                'value' => '3',
                'hidden' => true,
            ],
        ]]);

        $this->assertTrue($context->fields[0]['hidden']);
        $this->assertNull($context->fields[0]['value']);
    }

    #[Test]
    public function itKeepsTheValueOfAFieldTheAdministratorCanSee(): void
    {
        $context = $this->normalize(['fields' => [
            [
                'path' => 'title',
                'label' => 'Page Title',
                'type' => 'input',
                'value' => 'About us',
                'hidden' => false,
            ],
        ]]);

        $this->assertSame('About us', $context->fields[0]['value']);
    }

    #[Test]
    public function itCarriesALongTextInFull(): void
    {
        $text = str_repeat('é', 10000);

        $context = $this->normalize(['fields' => [$this->textarea('data.description', $text)]]);

        $this->assertSame($text, $context->fields[0]['value']);
        $this->assertFalse($context->fields[0]['valueTruncated']);
    }

    /**
     * A field whose text was cut must never read as complete, or a change to it deletes the rest (#500).
     */
    #[Test]
    public function itFlagsAValueItHadToCut(): void
    {
        $context = $this->normalize(['fields' => [$this->textarea('data.description', str_repeat('a', 10001))]]);

        $this->assertSame(10000, mb_strlen($context->fields[0]['value']));
        $this->assertTrue($context->fields[0]['valueTruncated']);
    }

    #[Test]
    public function itRecognizesPrefixesFromAnOlderTabWithoutPerFieldFlags(): void
    {
        $prefix = str_repeat('a', 498) . '😀'; // 500 UTF-16 code units in the old browser bridge
        $plainText = str_repeat('a', 500);
        $context = $this->normalize([
            'truncated' => ['values' => true],
            'fields' => [
                $this->textarea('description', $prefix),
                $this->textarea('body', $plainText),
                $this->textarea('title', 'Summer sale'),
                ['valueTruncated' => false] + $this->textarea('knownComplete', $plainText),
                ['path' => 'category_ids', 'value' => range(1, 200)],
            ],
        ]);

        $this->assertSame([true, true, false, false, false], array_column($context->fields, 'valueTruncated'));
        $complete = $this->normalize(['fields' => [$this->textarea('body', $plainText)]]);
        $this->assertFalse($complete->fields[0]['valueTruncated']);
    }

    #[Test]
    public function itKeepsTheFlagOfAValueTheBrowserCut(): void
    {
        $field = ['valueTruncated' => true] + $this->textarea('data.description', 'The beginning');

        $context = $this->normalize(['fields' => [$field]]);

        $this->assertTrue($context->fields[0]['valueTruncated']);
    }

    /**
     * Thirty long texts are over the byte cap together. Every field has to survive that, and each one
     * that lost text has to say so.
     */
    #[Test]
    public function itCutsLongValuesBeforeItDropsAFieldFromAnOversizedForm(): void
    {
        $fields = array_map(
            fn (int $number): array => $this->textarea('data.text_' . $number, str_repeat('a', 9000)),
            range(1, 30)
        );

        $context = $this->normalize(['fields' => $fields]);

        $this->assertCount(30, $context->fields);
        foreach ($context->fields as $field) {
            $this->assertSame($field['valueTruncated'] ? 500 : 9000, mb_strlen($field['value']));
        }
        $this->assertContains(true, array_column($context->fields, 'valueTruncated'));
        $this->assertContains(false, array_column($context->fields, 'valueTruncated'));
    }

    #[Test]
    public function itKeepsAsManyMultibyteFieldsAsFitAfterRemovingOptionsAndShorteningText(): void
    {
        $text = str_repeat('😀', 501);
        $fields = array_map(
            fn (int $number): array => $this->textarea('text_' . $number, $text) + [
                'options' => [['value' => '1', 'label' => 'Été']],
            ],
            range(1, 100)
        );

        $kept = $this->normalize(['fields' => $fields])->fields;

        $this->assertNotEmpty($kept);
        $this->assertLessThan(count($fields), count($kept));
        $this->assertSame([], $kept[0]['options']);
        $this->assertSame(str_repeat('😀', 500), $kept[0]['value']);
        $this->assertTrue($kept[0]['valueTruncated']);
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        $this->assertLessThanOrEqual(ChatPanel::FORM_BYTE_CAP, strlen(json_encode($kept, $flags)));
        $next = $kept[0];
        $next['path'] = 'text_' . (count($kept) + 1);
        $this->assertGreaterThan(ChatPanel::FORM_BYTE_CAP, strlen(json_encode([...$kept, $next], $flags)));
    }

    /**
     * @return array<string, mixed>
     */
    private function textarea(string $path, string $value): array
    {
        return ['path' => $path, 'label' => 'Text', 'type' => 'textarea', 'value' => $value];
    }

    private function normalize(array $extra): \MagoAssistant\Mago\Model\Form\PageContext
    {
        $context = (new PageContextNormalizer(new FormPolicy()))->normalize($extra + [
            'hasForm' => true,
            'route' => '/admin/catalog/product/edit/id/1/',
            'namespace' => 'product_form',
            'entityType' => 'product',
            'entityId' => '1',
            'fields' => [],
        ]);

        $this->assertNotNull($context, 'the payload should normalize to a context');

        return $context;
    }
}
