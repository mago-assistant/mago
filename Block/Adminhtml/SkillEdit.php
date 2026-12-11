<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Phrase;
use MagoAssistant\Mago\Api\Acl;
use MagoAssistant\Mago\Api\Tool\OptInToolInterface;
use MagoAssistant\Mago\Api\Tool\ToolInterface;
use MagoAssistant\Mago\Service\Manifest\ConsentSummary;
use MagoAssistant\Mago\Service\Manifest\ManifestTool;
use MagoAssistant\Mago\Service\Skills\PermissionChecker;
use MagoAssistant\Mago\Service\Skills\SwitchOnCheck;
use MagoAssistant\Mago\Service\Tool\AdminDescription;
use MagoAssistant\Mago\Service\Tool\ToolRegistry;

class SkillEdit extends Template
{
    public function __construct(
        Context $context,
        private readonly ToolRegistry $toolRegistry,
        private readonly ResourceConnection $resourceConnection,
        private readonly AdminDescription $adminDescription,
        private readonly PermissionChecker $permissionChecker,
        private readonly ConsentSummary $consentSummary,
        private readonly SwitchOnCheck $switchOnCheck,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Viewing the permissions and changing them are separate grants (#195).
     */
    public function canEdit(): bool
    {
        return $this->_authorization->isAllowed('MagoAssistant_Mago::skills_write');
    }

    public function getSkill(): ?ToolInterface
    {
        $skillName = $this->getRequest()->getParam('skill_name');
        return $skillName ? $this->toolRegistry->getToolByName($skillName) : null;
    }

    public function getSkillDescription(): string
    {
        $skill = $this->getSkill();

        return $skill ? $this->adminDescription->of($skill) : '';
    }

    public function getAdminUsers(): array
    {
        $connection = $this->resourceConnection->getConnection();
        $userTable = $this->resourceConnection->getTableName('admin_user');

        $select = $connection->select()
            ->from($userTable, ['user_id', 'username', 'firstname', 'lastname'])
            ->where('is_active = ?', 1)
            ->order('username ASC');

        return $connection->fetchAll($select);
    }

    public function getCurrentPermissions(): array
    {
        $skill = $this->getSkill();
        if (!$skill) {
            return [];
        }

        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('mago_skill_permission');

        $select = $connection->select()
            ->from($table, ['admin_user_id', 'permission'])
            ->where('skill_name = ?', $skill->getName());

        $rows = $connection->fetchAll($select);
        $result = [];
        foreach ($rows as $row) {
            $result[(int)$row['admin_user_id']] = $row['permission'];
        }
        return $result;
    }

    /**
     * What the empty option means: a per-user tool is refused until granted, any other tool follows
     * the role's ACL
     */
    public function getDefaultPermissionLabel(): Phrase
    {
        $skill = $this->getSkill();
        if ($skill instanceof OptInToolInterface) {
            return __('Default (off)');
        }

        return $skill?->getMagentoAcl() === Acl::MAGO_PER_USER
            ? __('Default (not granted)')
            : __('Default (ACL)');
    }

    /**
     * The module a skill Mago did not write comes from, or null for one of Mago's own. Such a skill
     * is off until a user is given it here.
     */
    public function getDeclaringModule(): ?string
    {
        $skill = $this->getSkill();

        return $skill instanceof OptInToolInterface ? $skill->getDeclaringModule() : null;
    }

    /**
     * Whether giving the skill to a user now switches it on for the first time, which is stored
     * only with the notice confirmed.
     */
    public function needsConfirmation(): bool
    {
        $skill = $this->getSkill();

        return $skill instanceof OptInToolInterface && !$this->permissionChecker->isGrantedToAnyone($skill->getName());
    }

    /**
     * What is wrong with a skill Mago did not write, as mago:tool:verify reports it: a failure
     * keeps it off, a warning is for the admin to weigh before switching it on.
     *
     * @return array{failures: list<string>, warnings: list<string>}
     */
    public function getSwitchOnFindings(): array
    {
        $skill = $this->getSkill();

        return $skill instanceof OptInToolInterface
            ? $this->switchOnCheck->of($skill)
            : ['failures' => [], 'warnings' => []];
    }

    /**
     * What the skill does and which fields of its answers the AI provider gets to read, per action.
     *
     * @return list<array{name: string, description: string, kind: string, readable: list<string>, all_readable: bool}>
     */
    public function getConsentSummary(): array
    {
        $skill = $this->getSkill();

        return $skill instanceof ManifestTool ? $this->consentSummary->of($skill) : [];
    }

    public function getSaveUrl(): string
    {
        return $this->getUrl('mago/skills/savePermissions');
    }

    public function getBackUrl(): string
    {
        return $this->getUrl('mago/skills/index');
    }
}
