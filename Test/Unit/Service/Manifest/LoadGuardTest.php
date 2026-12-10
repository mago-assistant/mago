<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Manifest;

use MagoAssistant\Mago\Model\Manifest\Config\Converter;
use MagoAssistant\Mago\Service\Manifest\LoadGuard;
use MagoAssistant\Mago\Service\Manifest\Placeholders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a manifest may not declare. The admin confirms a write on a card made before any step runs,
 * so a write may only use what is known then; and a tool calls its module's routes, not Mago's.
 */
final class LoadGuardTest extends TestCase
{
    private const ID = '<param name="id" type="integer" required="true" in="path"/>';

    /**
     * @return iterable<string, array{0: string, 1: ?string}>
     */
    public static function actions(): iterable
    {
        yield 'a write to a record an earlier step looks up' => [
            '<action name="close" description="d">'
            . '<step name="find" method="GET" path="rma/search"/>'
            . '<step name="save" method="PUT" path="rma/{steps.find.entity_id}"/></action>',
            'action "close" step "save" writes with the route rma/{steps.find.entity_id}, a value an earlier '
            . 'step looks up.',
        ];
        yield 'a delete of a record an earlier step looks up' => [
            '<action name="drop" description="d">'
            . '<step name="find" method="GET" path="rma/search"/>'
            . '<step name="gone" method="DELETE" path="rma/{steps.find.entity_id}"/></action>',
            'action "drop" step "gone" writes with the route',
        ];
        yield 'a body field an earlier step fills in' => [
            '<action name="copy" description="d">' . self::ID
            . '<step name="load" method="GET" path="rma/{id}"/>'
            . '<step name="save" method="POST" path="rma"><field name="order_id" value="{steps.load.order_id}"/>'
            . '</step></action>',
            'action "copy" step "save" writes with the field "order_id" ({steps.load.order_id})',
        ];
        yield 'a body field that mixes a parameter with an earlier step' => [
            '<action name="copy" description="d">' . self::ID
            . '<step name="load" method="GET" path="rma/{id}"/>'
            . '<step name="save" method="PUT" path="rma/{id}">'
            . '<field name="title" value="RMA {id} of {steps.load.increment_id}"/></step></action>',
            'writes with the field "title"',
        ];
        yield 'a route of Mago itself' => [
            '<action name="talk" description="d" method="POST" path="mago/chat"/>',
            'action "talk" calls a route of Mago itself (mago/chat); a tool calls the routes of its own module',
        ];
        yield 'a route of Mago itself, read only and written otherwise' => [
            '<action name="peek" description="d" method="GET" path="/MAGO/conversations" readonly="true"/>',
            'action "peek" calls a route of Mago itself',
        ];
        yield 'a first segment that can be Mago by its enum' => [
            '<action name="any" description="d" method="POST" path="{area}/chat">'
            . '<param name="area" type="string" required="true" in="path" enum="rma,mago"/></action>',
            'action "any" calls a route of Mago itself',
        ];
        yield 'a read whose route an earlier step fills in' => [
            '<action name="items" description="d" readonly="true">'
            . '<step name="find" method="GET" path="rma/search"/>'
            . '<step name="lines" method="GET" path="rma/{steps.find.entity_id}/items"/></action>',
            null,
        ];
        yield 'a write that only depends on an earlier step to run at all' => [
            '<action name="notify" description="d">' . self::ID
            . '<step name="load" method="GET" path="rma/{id}"/>'
            . '<step name="mail" method="POST" path="rma/{id}/notify" when="{steps.load.notify}"/></action>',
            null,
        ];
        yield 'a write from parameters, with a read after it' => [
            '<action name="save" description="d" result="{steps.reload}">' . self::ID
            . '<param name="status_id" type="integer"/>'
            . '<step name="save" method="PUT" path="rma/{id}"><field name="status_id" value="{status_id}"/></step>'
            . '<step name="reload" method="GET" path="rma/{id}"/></action>',
            null,
        ];
        yield 'a module route that merely starts with the same letters' => [
            '<action name="list" description="d" method="GET" path="magonia/items" readonly="true"/>',
            null,
        ];
    }

    #[Test]
    #[DataProvider('actions')]
    public function aToolIsRefusedForWhatNoToolMayDeclare(string $action, ?string $expected): void
    {
        $document = new \DOMDocument();
        $document->loadXML(
            '<config version="1"><tool name="vendor_module" acl="V::a" module="Vendor_Module" description="d">'
            . $action . '</tool></config>'
        );
        $tools = (new Converter())->convert($document);

        $refusal = (new LoadGuard(new Placeholders()))->refusal($tools['vendor_module']);

        if ($expected === null) {
            self::assertNull($refusal);

            return;
        }
        self::assertNotNull($refusal);
        self::assertStringContainsString($expected, $refusal);
    }

    #[Test]
    public function aResolvedPathIsMagosOwnWhateverItsCaseOrEncoding(): void
    {
        $guard = new LoadGuard(new Placeholders());

        self::assertTrue($guard->isOwnRoute('mago/chat'));
        self::assertTrue($guard->isOwnRoute('/Mago/confirm/5'));
        self::assertTrue($guard->isOwnRoute('%6Dago/chat'));
        self::assertTrue($guard->isOwnRoute('mago'));
        self::assertFalse($guard->isOwnRoute('rma/mago'));
        self::assertFalse($guard->isOwnRoute('mago-things/5'));
    }

    /**
     * What an admin is given is stored under the tool's name, so the name is the module's: just
     * that, or that and a word of the module's own. Letters the module's name merely starts with,
     * another module's name and a free name are all refused, with the name to use.
     *
     * @return iterable<string, array{0: string, 1: string, 2: bool}>
     */
    public static function names(): iterable
    {
        yield 'the name of the module' => ['mageos_rma', 'MageOS_RMA', true];
        yield 'the name of the module and a word' => ['mageos_rma_labels', 'MageOS_RMA', true];
        yield 'a free name' => ['rma', 'MageOS_RMA', false];
        yield 'the vendor alone' => ['mageos', 'MageOS_RMA', false];
        yield 'another module of the same vendor' => ['mageos_rmaplus', 'MageOS_RMA', false];
        yield 'another module' => ['vendor_returns', 'MageOS_RMA', false];
        yield 'the module name somewhere else in it' => ['my_mageos_rma', 'MageOS_RMA', false];
        yield 'digits in the module name' => ['acme_shop2_orders', 'Acme_Shop2', true];
    }

    #[Test]
    #[DataProvider('names')]
    public function aToolIsNamedAfterItsModule(string $name, string $module, bool $allowed): void
    {
        $document = new \DOMDocument();
        $document->loadXML(
            '<config version="1"><tool name="' . $name . '" acl="V::a" module="' . $module . '" description="d">'
            . '<action name="list" description="d" method="GET" path="x"/></tool></config>'
        );
        $tool = (new Converter())->convert($document)[$name];

        $refusal = (new LoadGuard(new Placeholders()))->refusal($tool);

        if ($allowed) {
            self::assertNull($refusal);

            return;
        }
        $prefix = strtolower($module);
        self::assertSame(
            'its name has to be "' . $prefix . '", the name of its module in lower case, or start with "'
            . $prefix . '_". What an admin is given is stored under the name of the tool, so the name says '
            . 'whose tool it is and no other module can take it',
            $refusal
        );
    }
}
