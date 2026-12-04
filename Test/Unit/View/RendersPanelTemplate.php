<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\View;

use Magento\Framework\Escaper;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\ZendEscaper;

/**
 * Renders view/adminhtml/templates/chat/panel.phtml against a stub block, so a test can pin
 * the HTML the panel produces. The stub answers the methods the template calls with fixed data.
 */
trait RendersPanelTemplate
{
    /**
     * @param array<string, string> $overrides values for the stub block, keyed by property name
     */
    private function renderPanel(array $overrides = []): string
    {
        $block = new class ($overrides) {
            /** @var array<string, mixed> */
            private array $values;

            /**
             * @param array<string, mixed> $overrides
             */
            public function __construct(array $overrides)
            {
                $this->values = array_merge([
                    'accentColor' => '#E65000',
                    'textColor' => '#FFFFFF',
                    'canUse' => true,
                    'jsConfig' => '{"streamUrl":"https://admin.test/mago/chat/stream","i18n":{}}',
                    'skills' => '[]',
                    'commands' => '[]',
                ], $overrides);
            }

            public function getChildHtml(string $alias): string
            {
                if ($alias !== 'mago.conversation') {
                    return '';
                }

                return (static function (object $block, Escaper $escaper, string $file): string {
                    ob_start();
                    include $file;
                    return (string)ob_get_clean();
                })($this, $this->escaper, dirname(__DIR__, 3) . '/view/adminhtml/templates/chat/conversation.phtml');
            }

            public function escaper(Escaper $escaper): void
            {
                $this->escaper = $escaper;
            }

            private Escaper $escaper;

            public function isVisible(): bool
            {
                return true;
            }

            public function getAccentColor(): string
            {
                return $this->values['accentColor'];
            }

            public function getTextColor(): string
            {
                return $this->values['textColor'];
            }

            public function getAssistantName(): string
            {
                return 'Mago';
            }

            public function getAdminFirstName(): string
            {
                return 'Ada';
            }

            public function canUseAssistant(): bool
            {
                return $this->values['canUse'];
            }

            /**
             * @return array<int, array{question: string, icon: string}>
             */
            public function getExampleQuestions(): array
            {
                return [['question' => 'Which products are low on stock?', 'icon' => 'stock']];
            }

            public function getJsConfig(): string
            {
                return $this->values['jsConfig'];
            }

            public function getFormKey(): string
            {
                return 'form-key-123';
            }

            public function getSkillsJson(): string
            {
                return $this->values['skills'];
            }

            public function getCommandsJson(): string
            {
                return $this->values['commands'];
            }
        };

        $escaper = $this->escaper();
        $block->escaper($escaper);

        return (static function (object $block, Escaper $escaper, string $file): string {
            ob_start();
            include $file;
            return (string)ob_get_clean();
        })($block, $escaper, dirname(__DIR__, 3) . '/view/adminhtml/templates/chat/panel.phtml');
    }

    /**
     * The escaper looks inline translation up through the ObjectManager, which a unit test does
     * not have, so it is handed one that is switched off.
     */
    private function escaper(): Escaper
    {
        $escaper = new Escaper();
        $inline = new class implements InlineInterface {
            public function getAdditionalHtmlAttribute($tagName = null)
            {
                return null;
            }

            public function isAllowed()
            {
                return false;
            }

            public function processResponseBody(&$body, $isJson = false)
            {
                return $this;
            }

            public function getParser()
            {
                throw new \LogicException('Inline translation is off in this test');
            }
        };
        (new \ReflectionProperty(Escaper::class, 'translateInline'))->setValue($escaper, $inline);
        (new \ReflectionProperty(Escaper::class, 'escaper'))->setValue($escaper, new ZendEscaper());

        return $escaper;
    }

    private function panelFixture(string $name): string
    {
        return (string)file_get_contents(__DIR__ . '/_files/' . $name);
    }
}
