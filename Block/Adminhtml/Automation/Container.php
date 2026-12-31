<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Block\Adminhtml\Automation;

use Magento\Backend\Block\Widget\Container as WidgetContainer;
use Magento\Backend\Block\Widget\Context;
use MagoAssistant\Mago\Api\Automation\Automation;
use MagoAssistant\Mago\Api\Automation\AutomationStatus;
use MagoAssistant\Mago\Block\Adminhtml\Job\JobActionButton;
use MagoAssistant\Mago\Controller\Adminhtml\Automations\Control;
use MagoAssistant\Mago\Model\Automation\AutomationRepositoryInterface;
use MagoAssistant\Mago\Service\Automation\Handler\ScheduledPromptHandler;

/**
 * The buttons of an automation's page: back, and the controls that fit its status
 */
class Container extends WidgetContainer
{
    protected $_template = 'MagoAssistant_Mago::flags/container.phtml';

    public function __construct(
        Context $context,
        private readonly AutomationRepositoryInterface $automations,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    protected function _construct(): void
    {
        parent::_construct();

        $this->buttonList->add('back', [
            'label' => __('Back'),
            'onclick' => sprintf("setLocation('%s')", $this->getUrl('mago/automations/index')),
            'class' => 'back',
        ]);

        $automation = $this->automations->getById((int)$this->getRequest()->getParam('id'));
        if ($automation === null || !$this->_authorization->isAllowed(Control::ADMIN_RESOURCE)) {
            return;
        }

        if ($automation->status === AutomationStatus::Active) {
            $this->addControl($automation, Control::OPERATION_RUN_NOW, __('Run Now'), 'action-secondary', $this->runNowConfirmation($automation));
            $this->addControl($automation, Control::OPERATION_PAUSE, __('Pause'), 'action-secondary');
        } else {
            $this->addControl($automation, Control::OPERATION_RESUME, __('Resume'), 'primary');
        }
        $this->addControl($automation, Control::OPERATION_DELETE, __('Delete'), 'delete', [
            (string)__('Delete "%1"?', $automation->name),
            (string)__('It stops running. Its earlier runs, and the conversations and jobs they created, are kept.'),
            (string)__('Delete the automation'),
            (string)__('Keep it'),
        ]);
    }

    /**
     * A run that costs something is confirmed first; a check that only reads is not
     *
     * @return array{0: string, 1: string, 2: string, 3: string}|null
     */
    private function runNowConfirmation(Automation $automation): ?array
    {
        $message = match (true) {
            $automation->type === ScheduledPromptHandler::TYPE => (string)__('Mago asks the AI your question now, which uses AI credits, and sends the answer the way a scheduled run does: recipients get a real email.'),
            default => null,
        };

        return $message === null ? null : [
            (string)__('Run "%1" now?', $automation->name),
            $message,
            (string)__('Run Now'),
            (string)__('Not now'),
        ];
    }

    /**
     * Handled by the page's delegated click handler, like the job page's buttons: the page swaps its
     * buttons in place when it refreshes, and Magento's onclick listeners do not survive that
     *
     * @param array{0: string, 1: string, 2: string, 3: string}|null $confirmation
     */
    private function addControl(Automation $automation, string $operation, \Stringable|string $label, string $class, ?array $confirmation = null): void
    {
        $this->buttonList->add($operation, [
            'label' => $label,
            'data_attribute' => [JobActionButton::DATA_ATTRIBUTE => JobActionButton::options(
                $this->getUrl('mago/automations/control'),
                ['id' => $automation->id, 'operation' => $operation],
                ...($confirmation ?? [])
            )],
            'class' => $class,
        ]);
    }
}
