<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Tool;

use MagoAssistant\Mago\Service\Skills\System\ModuleVersion;
use MagoAssistant\Mago\Service\Tool\ToolModule;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeOptInTool;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ToolModuleTest extends TestCase
{
    #[Test]
    public function aToolOfThisModuleIsMagos(): void
    {
        $tool = (new \ReflectionClass(ModuleVersion::class))->newInstanceWithoutConstructor();

        self::assertSame('Mago', (new ToolModule())->of($tool));
    }

    /**
     * A manifest tool is built from a class of this module, so its module is the one that declared
     * it, not the namespace of the class.
     */
    #[Test]
    public function aToolFromAManifestNamesTheModuleThatDeclaredIt(): void
    {
        $tool = new FakeOptInTool('rma', ['search'], ['search'], 'Vendor_Returns::rma', 'Vendor_Returns');

        self::assertSame('Vendor_Returns', (new ToolModule())->of($tool));
    }

    #[Test]
    public function anAddOnsToolNamesItsModuleFromTheNamespace(): void
    {
        require_once __DIR__ . '/_files/AddOnTool.php';
        $tool = new \Acme\IssueTracker\Service\Skills\AddOnTool();

        self::assertSame('Acme_IssueTracker', (new ToolModule())->of($tool));
    }
}
