<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills;

use MagoAssistant\Mago\Test\Unit\Fakes\FakeAclAuthorization;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAction;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAdminAwareAction;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeSkill;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AbstractSkillRefusalTest extends TestCase
{
    #[Test]
    public function anActionThatNeedsTheAdminGetsItForItsRefusal(): void
    {
        $action = new FakeAdminAwareAction('create', ['not_created' => true]);
        $skill = new FakeSkill('products', new FakeAclAuthorization([]), ['create' => $action]);

        self::assertSame(['not_created' => true], $skill->findRefusalFor(['action' => 'create', 'sku' => 'A'], 7));
        self::assertSame(7, $action->refusalChecks[0]['adminUserId']);
    }

    #[Test]
    public function anActionWithoutARefusalOrAnUnknownActionLetsTheCallThrough(): void
    {
        $skill = new FakeSkill('products', new FakeAclAuthorization([]), ['read' => new FakeAction('read', true)]);

        self::assertNull($skill->findRefusalFor(['action' => 'read'], 7));
        self::assertNull($skill->findRefusalFor(['action' => 'nope'], 7));
    }
}
