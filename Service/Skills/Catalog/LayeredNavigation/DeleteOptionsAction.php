<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\LayeredNavigation;

use Magento\Catalog\Api\ProductAttributeOptionManagementInterface;
use Magento\Framework\Exception\LocalizedException;
use MagoAssistant\Mago\Api\Skill\IrreversibleActionInterface;
use MagoAssistant\Mago\Api\Skill\ValidatingActionInterface;
use MagoAssistant\Mago\Api\Tool\ToolError;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Privacy\PiiClass;

/**
 * Deletes options no product uses; an option a product still has is refused (merge_options moves those)
 */
class DeleteOptionsAction implements IrreversibleActionInterface, ValidatingActionInterface
{
    public function __construct(
        private readonly FilterAttributes $filterAttributes,
        private readonly OptionSelection $optionSelection,
        private readonly ProductAttributeOptionManagementInterface $optionManagement,
        private readonly ErrorReporter $errorReporter
    ) {
    }

    public function getName(): string
    {
        return 'delete_options';
    }

    public function getDescription(): string
    {
        return 'Delete attribute options that no product uses';
    }

    public function getParameterSchema(): array
    {
        return [
            'attribute' => [
                'type' => 'string',
                'description' => 'Attribute code, from list_filters or audit_filters',
            ],
            'option_ids' => [
                'type' => 'array',
                'items' => ['type' => 'integer'],
                'description' => 'delete_options and merge_options: option ids from cleanup_options. For '
                    . 'merge_options the options to merge away',
            ],
        ];
    }

    public function getAclResource(): ?string
    {
        return null;
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function getFieldClassification(): array
    {
        return [PiiClass::ANY => [PiiClass::PUBLIC]];
    }

    public function getInstructions(): string
    {
        return 'When an error comes back with deleted, say which options were deleted before it failed and which '
            . 'were not.';
    }

    public function getImpacts(array $params, int $adminUserId): array
    {
        try {
            [$attribute, $labels] = $this->prepare($params);
        } catch (LocalizedException) {
            return [];
        }

        return [
            sprintf(
                'Deletes %d option(s) of "%s": %s.',
                count($labels),
                $attribute['label'],
                implode(', ', array_map(static fn (string $label) => '"' . $label . '"', $labels))
            ),
            'No product uses them. Their labels in every store view and their swatches are deleted too.',
        ];
    }

    public function findRefusal(array $params): ?array
    {
        try {
            $this->prepare($params);
        } catch (LocalizedException $e) {
            return ['error' => $e->getMessage()];
        }

        return null;
    }

    public function execute(array $params, int $adminUserId): array
    {
        try {
            [$attribute, $labels] = $this->prepare($params);
        } catch (LocalizedException $e) {
            return ['error' => $e->getMessage()];
        }

        // Each option is deleted on its own, so one that fails leaves the ones before it deleted.
        $deleted = [];
        foreach ($labels as $optionId => $label) {
            try {
                $this->optionManagement->delete($attribute['code'], (string)$optionId);
            } catch (\Exception $e) {
                $error = sprintf('Deleting "%s" failed: ', $label)
                    . $this->errorReporter->reportToolFailure('layered_navigation delete_options', $e);
                if ($deleted === []) {
                    return ['error' => $error];
                }

                return [
                    'error' => $error,
                    'error_code' => ToolError::PartlyCompleted->value,
                    'attribute' => $attribute['code'],
                    'deleted' => array_values($deleted),
                    'not_deleted' => array_values(array_diff_key($labels, $deleted)),
                ];
            }
            $deleted[$optionId] = $label;
        }

        return [
            'success' => true,
            'attribute' => $attribute['code'],
            'deleted' => array_values($labels),
        ];
    }

    /**
     * The attribute and the options to delete, after every check, against the products as they are now
     *
     * @param array $params
     * @return array{0: array, 1: array<int, string>} Attribute; option id => label
     * @throws LocalizedException
     */
    private function prepare(array $params): array
    {
        [$attribute, $options] = $this->optionSelection->resolve($params, 'option_ids');
        $inUse = array_intersect_key($this->filterAttributes->optionProductCounts($attribute), $options);
        if ($inUse !== []) {
            throw new LocalizedException(__(
                'Products still use %1. Merge them into another option with merge_options instead.',
                implode(', ', array_map(
                    static fn (int $optionId, int $count) => sprintf('"%s" (%d products)', $options[$optionId], $count),
                    array_keys($inUse),
                    $inUse
                ))
            ));
        }

        return [$attribute, $options];
    }
}
