<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Controller\Adminhtml\Skills;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Phrase;
use MagoAssistant\Mago\Api\Tool\OptInToolInterface;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Skills\PermissionChecker;
use MagoAssistant\Mago\Service\Skills\SwitchOnCheck;
use MagoAssistant\Mago\Service\Tool\ToolRegistry;

class SavePermissions extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MagoAssistant_Mago::skills_write';

    public function __construct(
        Context $context,
        private readonly ResourceConnection $resourceConnection,
        private readonly ToolRegistry $toolRegistry,
        private readonly ErrorReporter $errorReporter,
        private readonly PermissionChecker $permissionChecker,
        private readonly SwitchOnCheck $switchOnCheck
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $skillName = $this->getRequest()->getParam('skill_name', '');
        $skillName = is_string($skillName) ? $skillName : '';
        $permissions = $this->getRequest()->getParam('permissions', []);
        $permissions = is_array($permissions) ? $permissions : [];

        if (!$skillName) {
            $this->messageManager->addErrorMessage(__('Skill name is required.'));
            return $this->resultRedirectFactory->create()->setPath('mago/skills/index');
        }

        // A row is the only grant a per-user tool has, so never store one for a name no tool carries
        $tool = $this->toolRegistry->getToolByName($skillName);
        if ($tool === null) {
            $this->messageManager->addErrorMessage(__('Unknown skill "%1".', $skillName));
            return $this->resultRedirectFactory->create()->setPath('mago/skills/index');
        }

        // A tool Mago did not write is given knowingly, and to nobody while it fails a check. Only
        // what gives a user more than they have is held back: taking the tool away, lowering a
        // grant and leaving one as it is are stored whatever the tool's state.
        $refusal = $tool instanceof OptInToolInterface ? $this->refusalToGive($tool, $permissions) : null;
        if ($refusal !== null) {
            $permissions = array_diff_key($permissions, $refusal['held_back']);
        }

        try {
            $connection = $this->resourceConnection->getConnection();
            $table = $this->resourceConnection->getTableName('mago_skill_permission');

            foreach ($permissions as $userId => $permission) {
                $userId = (int)$userId;
                if (!$userId) {
                    continue;
                }

                if ($permission === '' || $permission === null) {
                    $connection->delete($table, [
                        'admin_user_id = ?' => $userId,
                        'skill_name = ?' => $skillName,
                    ]);
                    continue;
                }

                if (!in_array($permission, ['read', 'write', 'disabled'], true)) {
                    continue;
                }

                $connection->insertOnDuplicate($table, [
                    'admin_user_id' => $userId,
                    'skill_name' => $skillName,
                    'permission' => $permission,
                ], ['permission']);
            }

            if ($refusal === null) {
                $this->messageManager->addSuccessMessage(__('Permissions saved for skill "%1".', $skillName));
            } else {
                $this->messageManager->addErrorMessage($refusal['message']);
            }
        } catch (\Throwable $e) {
            $this->messageManager->addErrorMessage(__(
                'The permissions could not be saved. Reference: %1',
                $this->errorReporter->log('SavePermissions', $e)
            ));
        }

        return $this->resultRedirectFactory->create()->setPath(
            'mago/skills/edit',
            ['skill_name' => $skillName]
        );
    }

    /**
     * Why the users this request gives the skill to, or gives more of it, do not get it, with those
     * users; null when the request gives nobody more or nothing stands in the way.
     *
     * @param array<int|string, mixed> $permissions
     * @return array{held_back: array<int|string, mixed>, message: Phrase}|null
     */
    private function refusalToGive(OptInToolInterface $tool, array $permissions): ?array
    {
        $heldBack = $this->raises($permissions, $this->permissionChecker->permissionsFor($tool->getName()));
        if ($heldBack === []) {
            return null;
        }

        $faults = $this->switchOnCheck->of($tool)['failures'];
        if ($faults !== []) {
            return ['held_back' => $heldBack, 'message' => __(
                'No user was given more of the skill "%1": the module %2 has to fix this first: %3. '
                . 'Changes that take the skill away were saved.',
                $tool->getName(),
                $tool->getDeclaringModule(),
                implode(' | ', $faults)
            )];
        }

        // The first grant is what switches the skill on, and it is stored only with the notice confirmed
        if ($this->getRequest()->getParam('acknowledged') !== '1'
            && !$this->permissionChecker->isGrantedToAnyone($tool->getName())
        ) {
            return ['held_back' => $heldBack, 'message' => __(
                'The skill "%1" was not switched on. It comes from the module %2 and is not verified by Mago: '
                . 'tick the box above the Save button to confirm, then save again.',
                $tool->getName(),
                $tool->getDeclaringModule()
            )];
        }

        return null;
    }

    /**
     * The entries of the request that give a user more than the stored row does: read where there
     * was nothing or Disabled, write where there was less than write.
     *
     * @param array<int|string, mixed> $permissions
     * @param array<int, string> $stored admin user id => permission
     * @return array<int|string, mixed>
     */
    private function raises(array $permissions, array $stored): array
    {
        $rank = ['read' => 1, 'write' => 2];
        $raises = [];
        foreach ($permissions as $userId => $permission) {
            $asked = is_string($permission) ? ($rank[$permission] ?? 0) : 0;
            if ((int)$userId && $asked > ($rank[$stored[(int)$userId] ?? ''] ?? 0)) {
                $raises[$userId] = $permission;
            }
        }

        return $raises;
    }
}
