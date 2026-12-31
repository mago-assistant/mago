<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Catalog;

use MagoAssistant\Mago\Service\Skills\Catalog\ProductBulkUpdate;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAclAuthorization;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ProductBulkUpdateTest extends TestCase
{
    #[Test]
    public function aTextPreviewSaysTheAiWritesSampleTextsWhileTheAdminWaits(): void
    {
        $skill = new ProductBulkUpdate(new FakeAclAuthorization([]));

        self::assertSame('Writing 5 sample texts with AI; this can take a minute…', $skill->getStatusMessage('preview_update', ['generate_text' => ['attribute' => 'meta_description']]));
        self::assertSame('Preparing a preview…', $skill->getStatusMessage('preview_update', ['skus' => ['BAG-1']]));
        self::assertSame('Preparing a preview…', $skill->getStatusMessage('preview_update', ['generate_text' => 'meta_description']));
        self::assertNull($skill->getStatusMessage('queue_update', []));
    }
}
