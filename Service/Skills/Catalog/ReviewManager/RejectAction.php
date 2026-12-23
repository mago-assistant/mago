<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\ReviewManager;

use Magento\Review\Model\Review;
use MagoAssistant\Mago\Api\Skill\ActionInterface;
use MagoAssistant\Mago\Api\Tool\ToolError;
use MagoAssistant\Mago\Service\Privacy\PiiClass;

class RejectAction implements ActionInterface
{
    private const STATUS_NOT_APPROVED = 3;

    public function __construct(
        private readonly ReviewServices $reviewServices
    ) {
    }

    public function getName(): string
    {
        return 'reject';
    }

    public function getDescription(): string
    {
        return 'Reject a review by review ID (sets status to not approved)';
    }

    public function getParameterSchema(): array
    {
        return [
            'review_id' => [
                'type' => 'integer',
                'description' => 'The review ID to reject',
            ],
        ];
    }

    public function getAclResource(): ?string
    {
        return 'Magento_Review::reviews_all';
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function getFieldClassification(): array
    {
        // The ack message embeds a bare review id, too short for the vault-conceal pass to catch;
        // success alone tells the model the write worked.
        return [
            'success' => [PiiClass::PUBLIC],
            'message' => [PiiClass::STRIP],
        ];
    }

    public function getInstructions(): string
    {
        return '';
    }

    public function execute(array $params, int $adminUserId): array
    {
        if (!$adminUserId) {
            return ['error' => 'Admin user context is required'];
        }

        $reviewId = (int)($params['review_id'] ?? 0);
        if (!$reviewId) {
            return ['error' => 'review_id is required'];
        }

        $review = $this->reviewServices->createReview();
        $reviewResource = $this->reviewServices->getReviewResource();
        $reviewResource->load($review, $reviewId);

        if (!$review->getId()) {
            return ToolError::NotFound->result();
        }

        $review->setStatusId(self::STATUS_NOT_APPROVED);
        $reviewResource->save($review);
        $review->aggregate();

        return [
            'success' => true,
            'message' => 'Review #' . $reviewId . ' has been rejected',
        ];
    }
}
