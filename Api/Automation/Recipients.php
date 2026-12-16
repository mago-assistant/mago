<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Automation;


/**
 * Who hears about a run: the admin who owns the automation (by email), other email addresses, and the
 * Magento admin inbox.
 */
final class Recipients
{
    private const MAX_EMAILS = 10;

    /**
     * @param list<string> $emails
     */
    private function __construct(
        public readonly bool $isEmailingOwner,
        public readonly array $emails,
        public readonly bool $isUsingInbox
    ) {
    }

    /**
     * @param array<string, mixed> $params email_owner (default true), emails, admin_inbox (default true)
     * @throws AutomationException
     */
    public static function fromArray(array $params): self
    {
        $emails = array_values(array_unique(array_filter(array_map(
            static fn (mixed $email): string => strtolower(trim((string)$email)),
            (array)($params['emails'] ?? [])
        ))));
        foreach ($emails as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw AutomationException::because(sprintf('"%s" is not an email address.', $email));
            }
        }
        if (count($emails) > self::MAX_EMAILS) {
            throw AutomationException::because(sprintf('An automation emails at most %d extra addresses.', self::MAX_EMAILS));
        }

        return new self(($params['email_owner'] ?? true) !== false, $emails, ($params['admin_inbox'] ?? true) !== false);
    }

    public function describe(string $ownerName): string
    {
        $parts = array_merge(
            $this->isEmailingOwner ? [(string)__('email to %1', $ownerName)] : [],
            $this->emails === [] ? [] : [(string)__('email to %1', implode(', ', $this->emails))],
            $this->isUsingInbox ? [(string)__('the admin inbox when something needs you')] : []
        );

        return $parts === [] ? (string)__('nobody (only the run history)') : implode(', ', $parts);
    }

    /**
     * @return array{email_owner: bool, emails: list<string>, admin_inbox: bool}
     */
    public function toArray(): array
    {
        return ['email_owner' => $this->isEmailingOwner, 'emails' => $this->emails, 'admin_inbox' => $this->isUsingInbox];
    }
}
