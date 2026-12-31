<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Notification;

use MagoAssistant\Mago\Api\Automation\Automation;
use MagoAssistant\Mago\Service\Acl\AdminAccess;

/**
 * The owner and the extra addresses of an automation. An extra address that belongs to an active
 * admin user is treated as that admin, so their role decides whether they see customer data.
 */
class RecipientResolver implements RecipientResolverInterface
{
    public const CUSTOMER_DATA_RESOURCE = 'Magento_Customer::manage';

    public function __construct(
        private readonly AdminDirectoryInterface $admins,
        private readonly AdminAccess $adminAccess
    ) {
    }

    public function emailRecipients(Automation $automation): array
    {
        $recipients = [];
        $owner = $automation->recipients->isEmailingOwner ? $this->admins->activeById($automation->adminUserId) : null;
        if ($owner !== null) {
            $recipients[strtolower($owner['email'])] = $this->asAdmin($owner);
        }

        foreach ($automation->recipients->emails as $email) {
            $key = strtolower($email);
            if (isset($recipients[$key])) {
                continue;
            }
            $admin = $this->admins->activeByEmail($email);
            $recipients[$key] = $admin === null ? new Recipient($email, $email, false) : $this->asAdmin($admin);
        }

        return array_values($recipients);
    }

    /**
     * An admin user sees customer data only when their role may see customers
     *
     * @param array{user_id: string, email: string, firstname: string, lastname: string} $admin
     */
    private function asAdmin(array $admin): Recipient
    {
        return new Recipient(
            $admin['email'],
            trim($admin['firstname'] . ' ' . $admin['lastname']),
            $this->adminAccess->isAllowed((int)$admin['user_id'], self::CUSTOMER_DATA_RESOURCE),
            (int)$admin['user_id']
        );
    }
}
