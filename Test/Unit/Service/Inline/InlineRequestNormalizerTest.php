<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Inline;

use MagoAssistant\Mago\Model\Form\PageContext;
use MagoAssistant\Mago\Service\Inline\InlineFieldUnavailableException;
use MagoAssistant\Mago\Service\Inline\InlineRequestNormalizer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InlineRequestNormalizerTest extends TestCase
{
    #[Test]
    public function itDescribesTheFocusedFieldFromThePageContext(): void
    {
        $field = (new InlineRequestNormalizer())->normalize(['path' => 'product.price'], self::pageContext());

        self::assertSame('product.price', $field->path);
        self::assertSame('Price', $field->label);
        self::assertSame('19.99', $field->value);
    }

    #[Test]
    public function itKeepsTheFullValueTheSnapshotCutShort(): void
    {
        $description = str_repeat('Lorem ipsum ', 100);

        $field = (new InlineRequestNormalizer())->normalize(
            ['path' => 'product.description', 'value' => $description],
            self::pageContext()
        );

        self::assertSame($description, $field->value);
    }

    #[Test]
    public function itKeepsAValueOfExactlyTheCap(): void
    {
        $value = str_repeat('ä', InlineRequestNormalizer::FULL_VALUE_CAP);

        $field = (new InlineRequestNormalizer())->normalize(
            ['path' => 'product.description', 'value' => $value],
            self::pageContext()
        );

        self::assertSame($value, $field->value);
    }

    #[Test]
    public function itRefusesAValueOverTheCapInsteadOfCuttingIt(): void
    {
        $this->expectException(InlineFieldUnavailableException::class);
        $this->expectExceptionMessage('more than 20000 characters');

        (new InlineRequestNormalizer())->normalize(
            ['path' => 'product.description', 'value' => str_repeat('a', InlineRequestNormalizer::FULL_VALUE_CAP + 1)],
            self::pageContext()
        );
    }

    #[Test]
    public function itRefusesARichTextField(): void
    {
        $this->expectException(InlineFieldUnavailableException::class);
        $this->expectExceptionMessage('rich text');

        (new InlineRequestNormalizer())->normalize(['path' => 'product.short_description'], self::pageContext());
    }

    #[Test]
    public function itKeepsScalarValidationRulesOnly(): void
    {
        $field = (new InlineRequestNormalizer())->normalize(
            ['path' => 'product.meta_description', 'validation' => [
                'max_text_length' => 255,
                'required-entry' => true,
                'validate-number' => false,
                'some rule with spaces' => true,
                'nested' => ['a' => 1],
            ]],
            self::pageContext()
        );

        self::assertSame(['max_text_length' => 255, 'required-entry' => true], $field->validation);
        self::assertSame(255, $field->maxLength());
    }

    #[Test]
    public function itRefusesAFieldThatIsNotOnTheForm(): void
    {
        $this->expectException(InlineFieldUnavailableException::class);

        (new InlineRequestNormalizer())->normalize(['path' => 'product.cost'], self::pageContext());
    }

    #[Test]
    public function itRefusesAHiddenField(): void
    {
        $this->expectException(InlineFieldUnavailableException::class);

        (new InlineRequestNormalizer())->normalize(['path' => 'product.entity_id'], self::pageContext());
    }

    #[Test]
    public function itRefusesASecretField(): void
    {
        $this->expectException(InlineFieldUnavailableException::class);

        (new InlineRequestNormalizer())->normalize(['path' => 'product.api_key'], self::pageContext());
    }

    #[Test]
    public function itRefusesADisabledField(): void
    {
        $this->expectException(InlineFieldUnavailableException::class);

        (new InlineRequestNormalizer())->normalize(['path' => 'product.sku'], self::pageContext());
    }

    #[Test]
    public function itAcceptsAStoreViewFieldThatFollowsTheDefaultValue(): void
    {
        $field = (new InlineRequestNormalizer())->normalize(['path' => 'product.meta_title'], self::pageContext());

        self::assertTrue($field->usesDefaultValue);
    }

    #[Test]
    public function itCarriesWhatBecameOfTheLastProposal(): void
    {
        $field = (new InlineRequestNormalizer())->normalize(
            ['path' => 'product.price', 'proposal_state' => 'applied'],
            self::pageContext()
        );

        self::assertSame('applied', $field->proposalState);
    }

    #[Test]
    public function itIgnoresAnUnknownProposalState(): void
    {
        $field = (new InlineRequestNormalizer())->normalize(
            ['path' => 'product.price', 'proposal_state' => 'hacked'],
            self::pageContext()
        );

        self::assertSame('', $field->proposalState);
    }

    #[Test]
    public function itRefusesARequestWithoutAForm(): void
    {
        $this->expectException(InlineFieldUnavailableException::class);

        (new InlineRequestNormalizer())->normalize(['path' => 'product.price'], null);
    }

    #[Test]
    public function itRefusesARequestWithoutAPath(): void
    {
        $this->expectException(InlineFieldUnavailableException::class);

        (new InlineRequestNormalizer())->normalize('product.price', self::pageContext());
    }

    public static function pageContext(): PageContext
    {
        $fields = [
            self::field('product.price', 'Price', '19.99'),
            self::field('product.description', 'Description', str_repeat('Lorem ipsum ', 10)),
            self::field('product.meta_description', 'Meta Description', ''),
            self::field('product.entity_id', '', null, ['hidden' => true]),
            self::field('product.api_key', 'API key', null, ['redacted' => true, 'type' => 'password']),
            self::field('product.sku', 'SKU', 'MH01', ['disabled' => true]),
            self::field('product.meta_title', 'Meta Title', 'Jacket', ['disabled' => true, 'usesDefaultValue' => true]),
            self::field('product.short_description', 'Short Description', '<p>Bag</p>', ['type' => 'wysiwyg']),
            self::field('product.special_from_date', 'Special Price From', '', ['type' => 'date']),
            self::field('product.visibility', 'Visibility', '4', ['type' => 'select', 'options' => [
                ['value' => '1', 'label' => 'Not Visible Individually'],
                ['value' => '4', 'label' => 'Catalog, Search'],
            ]]),
            self::field('product.category_ids', 'Categories', '3,4', ['type' => 'multiselect', 'options' => [
                ['value' => '3', 'label' => 'Gear'],
                ['value' => '4', 'label' => 'Bags'],
                ['value' => '5', 'label' => 'Watches'],
            ]]),
        ];

        return new PageContext(
            route: '/admin/catalog/product/edit/id/1/',
            namespace: 'product_form',
            entityType: 'product',
            entityId: '1',
            isNewEntity: false,
            storeId: null,
            fields: $fields,
            fieldCount: count($fields)
        );
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function field(string $path, string $label, ?string $value, array $overrides = []): array
    {
        return $overrides + [
            'path' => $path,
            'label' => $label,
            'type' => 'input',
            'value' => $value,
            'options' => null,
            'required' => false,
            'disabled' => false,
            'hidden' => false,
            'usesDefaultValue' => false,
        ];
    }
}
