<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Form\PageForm;

use MagoAssistant\Mago\Block\Adminhtml\ChatPanel;
use MagoAssistant\Mago\Model\Form\PageContext;
use MagoAssistant\Mago\Service\Form\BlockedFormFields;
use MagoAssistant\Mago\Service\Form\FormPolicy;
use MagoAssistant\Mago\Service\Form\PageAccess;
use MagoAssistant\Mago\Service\Form\PageContextHolder;
use MagoAssistant\Mago\Service\Skills\Configuration\BlockedConfigPaths;
use MagoAssistant\Mago\Service\Skills\Form\PageForm\ReadFieldsAction;
use MagoAssistant\Mago\Service\Skills\Form\PageForm\WriteFieldsAction;
use MagoAssistant\Mago\Service\Url\AdminPath;
use MagoAssistant\Mago\Service\Url\EntityRouteMap;
use MagoAssistant\Mago\Service\Url\NewEntityUrlBuilder;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAclAuthorization;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAdminRouteAcl;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeBackendUrl;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConfigRepository;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeDesignConfigMetadata;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The model writes back the complete new value of a field. A text that was cut on the way to it, or on
 * the way back, without anyone being told, loses its end as soon as the administrator clicks Save (#500).
 */
final class LongFormValueTest extends TestCase
{
    private const CMS_SAVE = 'Magento_Cms::save';
    private const PAGE = '/admin/cms/page/edit/page_id/3/key/abc/';
    private const ROUTE_RESOURCES = ['cms/page/edit' => self::CMS_SAVE];
    private const DEFAULT_TOKENS = 4000;

    #[Test]
    public function readFieldsReturnsALongValueInFull(): void
    {
        $text = str_repeat('a', 1470) . 'Final clause: honor warranty.';

        $field = $this->read(['content' => $this->field($text)], ['content'])[0];

        self::assertSame($text, $field['value']);
        self::assertArrayNotHasKey('truncated', $field);
    }

    #[Test]
    public function readFieldsSaysWhenItOnlyHasTheBeginningOfAValue(): void
    {
        $field = $this->read(['content' => $this->field('The beginning', true)], ['content'])[0];

        self::assertSame('The beginning', $field['value']);
        self::assertTrue($field['truncated']);
        self::assertStringContainsString('only the beginning', $field['message']);
    }

    /**
     * ChatService would otherwise cut the result at the limit, in the middle of the second text.
     */
    #[Test]
    public function readFieldsLeavesOutAValueThatDoesNotFitNextToTheOthers(): void
    {
        $fields = ['content' => $this->field(str_repeat('a', 9000)), 'summary' => $this->field(str_repeat('b', 9000))];

        [$content, $summary] = $this->read($fields, ['content', 'summary']);

        self::assertSame(9000, strlen($content['value']));
        self::assertArrayNotHasKey('value', $summary);
        self::assertTrue($summary['truncated']);
        self::assertStringContainsString('separate call', $summary['message']);
    }

    #[Test]
    public function readFieldsDoesNotSuggestAnotherCallForAValueThatNeverFits(): void
    {
        $field = $this->read(['content' => $this->field(str_repeat('a', 5000))], ['content'], 1000)[0];

        self::assertArrayNotHasKey('value', $field);
        self::assertStringContainsString('Do not write to this field', $field['message']);
    }

    #[Test]
    public function writeFieldsStagesALongValueInFull(): void
    {
        $text = str_repeat('é', ChatPanel::FORM_VALUE_LENGTH_CAP);

        $result = $this->write(['content' => $this->field('Short')])->execute($this->changeContentTo($text), 1);

        self::assertSame($text, $result['client_directive']['changes'][0]['value']);
    }

    #[Test]
    public function writeFieldsRefusesAValueOverTheLimitInsteadOfCuttingIt(): void
    {
        $text = str_repeat('a', ChatPanel::FORM_VALUE_LENGTH_CAP + 1);

        $refusal = $this->write(['content' => $this->field('Short')])->findRefusal($this->changeContentTo($text));

        self::assertStringContainsString('10001 characters, and the limit is 10000', (string)($refusal['error'] ?? ''));
        self::assertStringNotContainsString('aaa', (string)($refusal['error'] ?? ''));
    }

    #[Test]
    public function writeFieldsRefusesAnOversizedValueForAFormItWouldNavigateTo(): void
    {
        $change = ['entity_type' => 'cms_page', 'entity_id' => '9']
            + $this->changeContentTo(str_repeat('a', ChatPanel::FORM_VALUE_LENGTH_CAP + 1));

        $refusal = $this->write(['content' => $this->field('Short')])->findRefusal($change);

        self::assertStringContainsString('too long to stage', (string)($refusal['error'] ?? ''));
    }

    #[Test]
    public function writeFieldsLeavesAFieldAloneWhenTheChatOnlySawItsBeginning(): void
    {
        $action = $this->write(['content' => $this->field('The beginning', true)]);

        $refusal = $action->findRefusal($this->changeContentTo('A new beginning'));
        $result = $action->execute($this->changeContentTo('A new beginning'), 1);

        self::assertStringContainsString('holds more text than the chat can read', (string)($refusal['error'] ?? ''));
        self::assertArrayNotHasKey('client_directive', $result);
    }

    /**
     * @param array<string, array<string, mixed>> $fields
     * @param string[] $paths
     * @return array<int, array<string, mixed>>
     */
    private function read(array $fields, array $paths, int $maxResponseTokens = self::DEFAULT_TOKENS): array
    {
        $action = new ReadFieldsAction(
            $this->holder($fields),
            $this->pageAccess(),
            (new FakeConfigRepository())->withMaxResponseTokens($maxResponseTokens)
        );

        return $action->execute(['field_paths' => $paths], 1)['fields'];
    }

    /**
     * @param array<string, array<string, mixed>> $fields
     */
    private function write(array $fields): WriteFieldsAction
    {
        return new WriteFieldsAction(
            $this->holder($fields),
            new EntityRouteMap(new FakeAdminRouteAcl(self::ROUTE_RESOURCES)),
            new SecureAdminUrl(new FakeBackendUrl()),
            (new \ReflectionClass(NewEntityUrlBuilder::class))->newInstanceWithoutConstructor(),
            new FormPolicy(),
            new BlockedFormFields(new BlockedConfigPaths(), new FakeDesignConfigMetadata()),
            $this->pageAccess()
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function changeContentTo(string $value): array
    {
        return [
            'form_namespace' => 'cms_page_form',
            'entity_id' => '3',
            'store_id' => '',
            'changes' => [['path' => 'content', 'value' => $value]],
        ];
    }

    private function pageAccess(): PageAccess
    {
        return new PageAccess(
            new AdminPath(new FakeBackendUrl()),
            new FakeAdminRouteAcl(self::ROUTE_RESOURCES),
            new FakeAclAuthorization([self::CMS_SAVE])
        );
    }

    /**
     * @param array<string, array<string, mixed>> $fields by path
     */
    private function holder(array $fields): PageContextHolder
    {
        $holder = new PageContextHolder();
        $holder->set(new PageContext(
            route: self::PAGE,
            namespace: 'cms_page_form',
            entityType: 'cms_page',
            entityId: '3',
            isNewEntity: false,
            storeId: null,
            fields: array_map(
                static fn (string $path, array $field): array => ['path' => $path] + $field,
                array_keys($fields),
                $fields
            ),
            fieldCount: count($fields)
        ));

        return $holder;
    }

    /**
     * @return array<string, mixed>
     */
    private function field(string $value, bool $isTruncated = false): array
    {
        return [
            'label' => 'Content',
            'type' => 'textarea',
            'value' => $value,
            'valueTruncated' => $isTruncated,
            'options' => null,
            'required' => false,
            'disabled' => false,
            'hidden' => false,
            'usesDefaultValue' => false,
        ];
    }
}
