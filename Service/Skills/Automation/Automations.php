<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Automation;

use MagoAssistant\Mago\Service\Skills\AbstractSkill;

class Automations extends AbstractSkill
{
    public const ACL_VIEW = 'MagoAssistant_Mago::automations';

    public function getName(): string
    {
        return 'automations';
    }

    protected function getBaseDescription(): string
    {
        return 'Set up, list, pause, resume, delete or run automations: questions and checks Mago runs on a schedule '
            . 'and reports on by email and in the admin inbox, such as a daily sales briefing, a sold-out alert, a '
            . 'Bestsellers category kept up to date, or a check that an integration keeps syncing.';
    }

    public function getMagentoAcl(array $input = []): string
    {
        return self::ACL_VIEW;
    }

    protected function getBaseInstructions(): string
    {
        return 'Use this when the admin wants something done regularly or whenever something happens ("every '
            . 'morning", "each Monday", "when a product sells out"). Pick the kind: '
            . 'create_scheduled_question for a recurring report, with the question exactly as Mago should ask it each '
            . 'time, self-contained (e.g. "Give an overview of the revenue of the last 7 days compared with the 7 days '
            . 'before, and the 5 best-selling products"); '
            . 'create_product_watch to report or change products that newly match a selection, checked often (e.g. '
            . 'every 15 minutes) for "when it happens" requests; '
            . 'create_category_sync to keep a category filled with a selection such as the top sellers; '
            . 'create_health_check to watch a cron job or incoming orders/reviews. '
            . 'Look up attribute values, categories and cron job codes first; never guess them. Ask for the time when '
            . 'the admin gave none for a daily or weekly one. The admin approves it on a card. Use list_automations '
            . 'to find an automation_id before changing one.';
    }
}
