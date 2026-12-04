<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Ai;

use MagoAssistant\Mago\Api\Ai\PromptContributorInterface;

/**
 * Joins what every registered contributor returns, in registration order. With none registered,
 * or none with something to say, it returns an empty string.
 */
class CompositePromptContributor implements PromptContributorInterface
{
    /**
     * @param PromptContributorInterface[] $contributors
     */
    public function __construct(private readonly array $contributors = [])
    {
    }

    public function contribute(?int $conversationId, int $adminUserId): string
    {
        $parts = [];
        foreach ($this->contributors as $contributor) {
            $text = trim($contributor->contribute($conversationId, $adminUserId));
            if ($text !== '') {
                $parts[] = $text;
            }
        }

        return implode("\n\n", $parts);
    }
}
