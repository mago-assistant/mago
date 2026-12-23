<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Manifest;

use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Framework\Module\Manager as ModuleManager;
use MagoAssistant\Mago\Api\Tool\OptInToolInterface;
use MagoAssistant\Mago\Model\Manifest\Config\Converter;
use MagoAssistant\Mago\Service\Api\InProcess\RouteResolver;
use MagoAssistant\Mago\Service\Manifest\ConsentSummary;
use MagoAssistant\Mago\Service\Manifest\ManifestTool;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeInternalApiClient;
use MagoAssistant\Mago\Test\Unit\Fakes\ManifestToolBuilder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The notice an admin confirms before switching a manifest tool on lists what the manifest really
 * declares, read through the same converter the tool is built from.
 */
final class ConsentSummaryTest extends TestCase
{
    private const MANIFEST = <<<'XML'
        <config version="1">
            <tool name="returns" acl="Vendor_Returns::rma" module="Vendor_Returns" description="Returns">
                <action name="search" description="Find returns" method="GET" path="returns/search" readonly="true">
                    <field name="status" class="public"/>
                    <field name="increment_id" class="public"/>
                    <field name="customer_email" class="tokenise" type="email"/>
                    <field name="admin_url" class="public"/>
                </action>
                <action name="comment" description="Add a comment" method="POST" path="returns/:id/comments">
                    <param name="id" type="integer" in="path" required="true"/>
                    <fields class="strip"/>
                </action>
                <action name="remove" description="Delete a return" method="DELETE" path="returns/:id">
                    <param name="id" type="integer" in="path" required="true"/>
                    <fields class="public"/>
                </action>
            </tool>
        </config>
        XML;

    #[Test]
    public function aManifestToolIsOffUntilGrantedAndNamesItsModule(): void
    {
        $tool = $this->tool();

        self::assertInstanceOf(OptInToolInterface::class, $tool);
        self::assertSame('Vendor_Returns', $tool->getDeclaringModule());
    }

    #[Test]
    public function eachActionIsListedWithWhatItDoesAndWhatTheProviderCanRead(): void
    {
        $summary = (new ConsentSummary())->of($this->tool());

        self::assertSame(['search', 'comment', 'remove'], array_column($summary, 'name'));
        self::assertSame(['Find returns', 'Add a comment', 'Delete a return'], array_column($summary, 'description'));
        self::assertSame(
            [ConsentSummary::READS, ConsentSummary::WRITES, ConsentSummary::CANNOT_BE_UNDONE],
            array_column($summary, 'kind'),
            'a DELETE cannot be undone whatever the manifest says'
        );
    }

    /**
     * Only what the manifest marks public counts as readable. A tokenised field is not, and neither
     * is one the privacy filter turns into a token whatever its rule (admin_url).
     */
    #[Test]
    public function onlyPublicFieldsCountAsReadable(): void
    {
        $summary = (new ConsentSummary())->of($this->tool());

        self::assertSame(['increment_id', 'status'], $summary[0]['readable']);
        self::assertFalse($summary[0]['all_readable'], 'fields the manifest does not name are stripped');
        self::assertSame([], $summary[1]['readable']);
        self::assertFalse($summary[1]['all_readable']);
    }

    /**
     * A rule the tool overrules is not listed: next to a link `url` always crosses as a token, and
     * a route's own `_links` are taken out of the answer.
     */
    #[Test]
    public function fieldsTheToolNeverSendsReadableAreNotListed(): void
    {
        $manifest = str_replace(
            '<field name="status" class="public"/>',
            '<field name="status" class="public"/><field name="url" class="public"/>'
            . '<field name="_links" class="public"/>'
            . '<link label="Return {increment_id}" route="returns/rma/view" param="id" from="entity_id"/>',
            self::MANIFEST
        );

        $summary = (new ConsentSummary())->of($this->tool($manifest));

        self::assertSame(['increment_id', 'status'], $summary[0]['readable']);
    }

    #[Test]
    public function aPublicCatchAllIsReportedAsEverything(): void
    {
        $summary = (new ConsentSummary())->of($this->tool());

        self::assertTrue($summary[2]['all_readable']);
        self::assertSame([], $summary[2]['readable']);
    }

    private function tool(string $manifest = self::MANIFEST): ManifestTool
    {
        $document = new \DOMDocument();
        $document->loadXML($manifest);
        $definitions = (new Converter())->convert($document);

        return ManifestToolBuilder::build(
            reset($definitions),
            new FakeInternalApiClient(),
            new SecureAdminUrl($this->createStub(BackendUrl::class)),
            $this->createStub(ModuleManager::class),
            $this->createStub(RouteResolver::class)
        );
    }
}
