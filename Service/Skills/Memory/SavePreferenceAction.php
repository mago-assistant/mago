<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Memory;

use MagoAssistant\Mago\Api\Skill\AdminAwareValidatingActionInterface;
use MagoAssistant\Mago\Api\Skill\ProposalActionInterface;
use MagoAssistant\Mago\Service\Memory\AdminMemory;
use MagoAssistant\Mago\Service\Memory\InvalidPreferenceException;
use MagoAssistant\Mago\Service\Memory\StaleMemoryException;
use MagoAssistant\Mago\Service\Privacy\PiiClass;

/**
 * Asks the admin with "Save for me" or "Just this time" before a report default is saved. The card is the
 * confirmation every write gets, bound to the stored proposal; this action words it, refuses what memory
 * cannot hold before a card is shown, and validates again when the admin saves.
 *
 * Saving needs the binding the card was shown with (ChatService hands it over as _proposal, after the model's
 * arguments are cut to the schema, so a model cannot supply one): the owner, the preference, the value and the
 * memory version. A call without it, or for another admin, or after the memory changed, saves nothing.
 */
class SavePreferenceAction implements ProposalActionInterface, AdminAwareValidatingActionInterface
{
    public function __construct(
        private readonly AdminMemory $adminMemory
    ) {
    }

    public function getName(): string
    {
        return 'save_preference';
    }

    public function getDescription(): string
    {
        return 'Propose saving a report default for this administrator; they approve it on a card';
    }

    public function getParameterSchema(): array
    {
        return [
            'preference' => [
                'type' => 'string',
                'enum' => array_keys(AdminMemory::DEFINITIONS),
                'description' => 'The default to remember. "' . AdminMemory::LOW_STOCK_THRESHOLD . '": the stock '
                    . 'below which product_data low_stock lists a product. Required by save_preference',
            ],
            'value' => [
                'type' => 'integer',
                'description' => 'The value the administrator asked to remember. Required by save_preference',
            ],
        ];
    }

    public function getAclResource(): ?string
    {
        return AdminMemory::DEFINITIONS[AdminMemory::LOW_STOCK_THRESHOLD]['acl'];
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function getFieldClassification(): array
    {
        return [
            'saved' => [PiiClass::PUBLIC],
            'preference' => [PiiClass::PUBLIC],
            'value' => [PiiClass::PUBLIC],
            'previous_value' => [PiiClass::PUBLIC],
            'message' => [PiiClass::PUBLIC],
        ];
    }

    public function getInstructions(): string
    {
        return 'When the administrator chose "Just this time", nothing was saved: use the value for this report '
            . 'only and do not ask again.';
    }

    public function findRefusalFor(array $params, int $adminUserId): ?array
    {
        if (!$this->adminMemory->isEnabled($adminUserId)) {
            return ['error' => 'Memory is switched off for this administrator, so nothing can be saved. They can '
                . 'switch it on under Stores > Mago Assistant > My Memory. Use the value for this report only.'];
        }

        try {
            $this->adminMemory->validate((string)($params['preference'] ?? ''), $params['value'] ?? null);
        } catch (InvalidPreferenceException $exception) {
            return ['error' => $exception->getMessage()];
        }

        return null;
    }

    public function getProposal(array $params, int $adminUserId): array
    {
        $key = (string)($params['preference'] ?? '');
        $definition = AdminMemory::DEFINITIONS[$key] ?? null;
        if ($definition === null) {
            throw new InvalidPreferenceException(__('Mago cannot remember "%1".', $key));
        }

        return [
            'question' => (string)__(
                'Change your %1 from %2 to %3 %4 for future reports? This applies to you only.',
                mb_strtolower($definition['label']),
                $this->current($adminUserId, $key),
                (int)($params['value'] ?? 0),
                $definition['unit']
            ),
            'confirm' => (string)__('Save for me'),
            'decline' => (string)__('Just this time'),
            'binding' => [
                'admin_user_id' => $adminUserId,
                'preference' => $key,
                'value' => (int)($params['value'] ?? 0),
                'memory_version' => $this->adminMemory->version($adminUserId),
            ],
        ];
    }

    public function execute(array $params, int $adminUserId): array
    {
        $refusal = $this->findRefusalFor($params, $adminUserId);
        if ($refusal !== null) {
            return $refusal;
        }

        $key = (string)$params['preference'];
        $binding = is_array($params['_proposal'] ?? null) ? $params['_proposal'] : [];
        if (($binding['admin_user_id'] ?? null) !== $adminUserId
            || ($binding['preference'] ?? null) !== $key
            || ($binding['value'] ?? null) !== (int)$params['value']
            || !is_int($binding['memory_version'] ?? null)
        ) {
            return ['error' => 'A preference is only saved from the card the administrator approved. Nothing was '
                . 'saved.'];
        }

        $previous = $this->current($adminUserId, $key);
        try {
            $value = $this->adminMemory->save($adminUserId, $key, $params['value'], $binding['memory_version']);
        } catch (StaleMemoryException $exception) {
            return ['error' => $exception->getMessage() . ' Ask again to see a new card with the current value.'];
        }

        return [
            'saved' => true,
            'preference' => $key,
            'value' => $value,
            'previous_value' => $previous,
            'message' => 'Saved for this administrator. Reports that leave the value out use it from now on.',
        ];
    }

    private function current(int $adminUserId, string $key): int
    {
        return $this->adminMemory->recall($adminUserId, $key) ?? AdminMemory::DEFINITIONS[$key]['default'];
    }
}
