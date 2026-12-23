<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Model\Manifest\Config;

use MagoAssistant\Mago\Model\Manifest\Config\Converter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The converter is the only place the XML is read; ManifestTool works on its arrays alone. So
 * every attribute and default the tool relies on is pinned here, against the documented example.
 */
final class ConverterTest extends TestCase
{
    /**
     * What the action says about the body wrapper and the order holds for its steps, and the name
     * of the action's own call cannot be given to a second step.
     */
    #[Test]
    public function anActionsBodyAndSortHoldForItsStepsAndMainIsTaken(): void
    {
        $document = new \DOMDocument();
        $document->loadXML(
            '<config version="1"><tool name="t" acl="V::a" module="Vendor_Module" description="d">'
            . '<action name="w" description="d" body="entity" sort="created_at:desc">'
            . '<step name="find" method="GET" path="x/search"/>'
            . '<step name="save" method="POST" path="x"/>'
            . '<step name="own" method="POST" path="y" body="other" sort="id"/></action></tool></config>'
        );
        $steps = (new Converter())->convert($document)['t']['actions']['w']['steps'];

        self::assertSame(['entity', 'entity', 'other'], array_column($steps, 'body'));
        self::assertSame(['created_at:desc', 'created_at:desc', 'id'], array_column($steps, 'sort'));

        $document->loadXML(
            '<config version="1"><tool name="t" acl="V::a" module="Vendor_Module" description="d">'
            . '<action name="a" description="d" method="GET" path="x">'
            . '<step name="main" method="POST" path="second"/></action></tool></config>'
        );
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('a <step> cannot have that name as well');
        (new Converter())->convert($document);
    }

    /** @var array<string, array<string, mixed>> */
    private array $tools;

    protected function setUp(): void
    {
        $document = new \DOMDocument();
        $document->load(__DIR__ . '/_files/mago_tools.xml');
        $this->tools = (new Converter())->convert($document);
    }

    #[Test]
    public function toolsAreKeyedByNameWithTheirHeaderAndInstructions(): void
    {
        self::assertSame(['mageos_rma'], array_keys($this->tools));
        $tool = $this->tools['mageos_rma'];

        self::assertSame('mageos_rma', $tool['name']);
        self::assertSame('MageOS_RMA::rma', $tool['acl']);
        self::assertSame('MageOS_RMA', $tool['module']);
        self::assertSame('Returns', $tool['title']);
        self::assertSame('Search and handle return requests.', $tool['description']);
        self::assertSame(
            'Resolve a number to an id with search before changing anything.',
            $tool['instructions']
        );
        self::assertSame(['search', 'create', 'approve'], array_keys($tool['actions']));
        self::assertSame('1', $tool['schema_version']);
    }

    #[Test]
    public function anActionWithMethodAndPathBecomesItsOwnSingleStep(): void
    {
        $search = $this->tools['mageos_rma']['actions']['search'];

        self::assertTrue($search['readonly']);
        self::assertFalse($search['irreversible']);
        self::assertNull($search['acl']);
        self::assertSame('Searching returns for {query}...', $search['status']);
        self::assertSame('', $search['instructions']);
        self::assertSame([[
            'name' => 'main',
            'method' => 'GET',
            'path' => 'rma/search',
            'body' => null,
            'when' => null,
            'sort' => 'created_at:desc',
            'fields' => [],
        ]], $search['steps']);
    }

    #[Test]
    public function paramsCarryLocationCriteriaAndDefaults(): void
    {
        $params = $this->tools['mageos_rma']['actions']['search']['params'];

        self::assertSame(['query', 'limit', 'store'], array_keys($params));
        self::assertSame([
            'name' => 'query',
            'type' => 'string',
            'description' => 'Part of the RMA number',
            'required' => true,
            'in' => 'criteria',
            'criteria' => 'increment_id',
            'condition' => 'like',
            'wrap' => '%',
            'items' => null,
            'enum' => [],
            'default' => null,
        ], $params['query']);
        self::assertSame('page_size', $params['limit']['in']);
        self::assertSame('10', $params['limit']['default']);
        self::assertFalse($params['limit']['required']);
        self::assertSame('store', $params['store']['in']);
    }

    #[Test]
    public function aParamWithoutLocationGoesInTheBodyAndAnEnumIsTrimmed(): void
    {
        $create = $this->tools['mageos_rma']['actions']['create'];

        self::assertSame('body', $create['params']['order_id']['in']);
        self::assertSame('integer', $create['params']['order_id']['type']);
        self::assertSame('array', $create['params']['tags']['type']);
        self::assertSame('string', $create['params']['tags']['items']);
        self::assertSame(['refund', 'replacement', 'repair'], $create['params']['tags']['enum']);
        self::assertSame('MageOS_RMA::rma_manage', $create['acl']);
        self::assertSame('rma', $create['steps'][0]['body']);
        self::assertSame('Only create an RMA for an order the customer named.', $create['instructions']);
    }

    #[Test]
    public function privacyFieldsPickAndLinksAreRead(): void
    {
        $search = $this->tools['mageos_rma']['actions']['search'];

        self::assertSame([
            'entity_id' => ['public'],
            'increment_id' => ['public'],
            '*' => ['strip'],
        ], $search['fields']);
        self::assertSame(['entity_id', 'increment_id'], $search['pick']);
        self::assertSame([[
            'label' => 'Open RMA {increment_id}',
            'route' => 'rma/rma/edit',
            'param' => 'entity_id',
            'from' => 'entity_id',
        ]], $search['links']);
    }

    #[Test]
    public function explicitStepsKeepOrderConditionsAndCastFields(): void
    {
        $publish = $this->tools['mageos_rma']['actions']['approve'];

        self::assertTrue($publish['irreversible']);
        self::assertSame('RMA {entity_id} is approved and the customer is told.', $publish['impact']);
        self::assertSame('{steps.save}', $publish['result']);
        self::assertSame(['load', 'save', 'comment'], array_column($publish['steps'], 'name'));
        self::assertSame('GET', $publish['steps'][0]['method']);
        self::assertSame('rma/{entity_id}', $publish['steps'][0]['path']);
        self::assertSame([
            ['name' => 'entity_id', 'value' => '{entity_id}', 'as' => 'int'],
            ['name' => 'status_id', 'value' => '3', 'as' => 'int'],
        ], $publish['steps'][1]['fields']);
        self::assertSame('rma', $publish['steps'][1]['body']);
        self::assertSame('{note}', $publish['steps'][2]['when']);
        self::assertSame([['name' => 'comment', 'value' => '{note}', 'as' => 'raw']], $publish['steps'][2]['fields']);
    }

    #[Test]
    public function readonlyOnAWritingRouteIsTreatedAsAWriteAndRemembered(): void
    {
        $document = new \DOMDocument();
        $document->loadXML(
            '<config version="1"><tool name="t" acl="V::a" module="Vendor_Module" description="d">'
            . '<action name="save" description="d" method="POST" path="x" readonly="true"/>'
            . '<action name="load" description="d" method="GET" path="x" readonly="true"/>'
            . '<action name="chain" description="d" readonly="true"><step name="a" method="GET" path="x"/>'
            . '<step name="b" method="PUT" path="x"/></action>'
            . '</tool></config>'
        );

        $actions = (new Converter())->convert($document)['t']['actions'];

        self::assertFalse($actions['save']['readonly']);
        self::assertTrue($actions['save']['readonly_declared']);
        self::assertTrue($actions['load']['readonly']);
        self::assertFalse($actions['chain']['readonly'], 'one writing step makes the whole action a write');
        self::assertFalse($this->tools['mageos_rma']['actions']['create']['readonly_declared']);
    }

    #[Test]
    public function anActionWithNeitherStepsNorRouteHasNoSteps(): void
    {
        $document = new \DOMDocument();
        $document->loadXML(
            '<config version="1"><tool name="t" acl="V::a" module="Vendor_Module" description="d">'
            . '<action name="a" description="d"/></tool></config>'
        );

        $tools = (new Converter())->convert($document);

        self::assertSame([], $tools['t']['actions']['a']['steps']);
        self::assertSame('', $tools['t']['title']);
    }

    #[Test]
    public function anActionsOwnRouteIsItsFirstStepAndItsStepsFollow(): void
    {
        $document = new \DOMDocument();
        $document->loadXML(
            '<config version="1"><tool name="t" acl="V::a" module="Vendor_Module" description="d">'
            . '<action name="save" description="d" method="POST" path="rma" readonly=" true ">'
            . '<param name="status" type="string" in="criteria"/>'
            . '<param name="flags" type="array" enum="0, 1,,2"/>'
            . '<step name="load" method="GET" path="rma/1"/></action></tool></config>'
        );

        $action = (new Converter())->convert($document)['t']['actions']['save'];

        self::assertSame(['main', 'load'], array_column($action['steps'], 'name'));
        self::assertSame(['POST', 'GET'], array_column($action['steps'], 'method'));
        self::assertTrue($action['readonly_declared'], 'whitespace around a boolean does not count');
        self::assertFalse($action['readonly']);
        self::assertSame('status', $action['params']['status']['criteria'], 'filters on its own name');
        self::assertSame(['0', '1', '2'], $action['params']['flags']['enum'], '"0" is a value');
    }

    /**
     * Two things a manifest cannot get wrong by leaving them out: a DELETE asks for the tick of an
     * irreversible write, and what an action does not name is stripped.
     */
    #[Test]
    public function aDeleteIsIrreversibleAndUnnamedFieldsAreStrippedWhateverTheManifestLeavesOut(): void
    {
        $document = new \DOMDocument();
        $document->loadXML(
            '<config version="1"><tool name="t" acl="V::a" module="Vendor_Module" description="d">'
            . '<action name="drop" description="d" method="DELETE" path="rma/{id}">'
            . '<param name="id" type="integer" required="true" in="path"/></action>'
            . '<action name="wipe" description="d">'
            . '<step name="save" method="PUT" path="rma/5"/><step name="gone" method="DELETE" path="rma/5/lock"/>'
            . '<field name="id" class="public"/></action>'
            . '<action name="save" description="d" method="PUT" path="rma/5">'
            . '<field name="id" class="public"/><fields class="tokenise" token="text"/></action>'
            . '</tool></config>'
        );
        $actions = (new Converter())->convert($document)['t']['actions'];

        self::assertTrue($actions['drop']['irreversible']);
        self::assertFalse($actions['drop']['irreversible_declared']);
        self::assertTrue($actions['wipe']['irreversible'], 'one DELETE among the steps is enough');
        self::assertFalse($actions['save']['irreversible']);

        self::assertSame(['*' => ['strip']], $actions['drop']['fields']);
        self::assertFalse($actions['drop']['catch_all_declared']);
        self::assertSame(['id' => ['public'], '*' => ['strip']], $actions['wipe']['fields']);
        self::assertSame(['id' => ['public'], '*' => ['tokenise', 'text']], $actions['save']['fields']);
        self::assertTrue($actions['save']['catch_all_declared']);
    }
}
