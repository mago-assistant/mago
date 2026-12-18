<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Sales\OrderManager;

use Magento\Framework\AuthorizationInterface;
use MagoAssistant\Mago\Api\Skill\ActionInterface;
use MagoAssistant\Mago\Service\Skills\Sales\OrderManager\Document\AbstractDocument;
use MagoAssistant\Mago\Service\Skills\Sales\OrderManager\Document\OrderHistory;

class GetDocumentAction implements ActionInterface
{
    public function __construct(
        private readonly AuthorizationInterface $authorization,
        private readonly OrderHistory $orderHistory,
        private readonly array $documentTypes = []
    ) {
    }

    public function getName(): string
    {
        return 'get_document';
    }

    public function getDescription(): string
    {
        return 'Get one order, invoice, shipment or credit memo by its own number. For the invoices, '
            . 'shipments or credit memos of an order, use list_documents with order_number. An order comes with '
            . 'its status_history: what staff, payment methods and integrations noted on it, such as whether '
            . 'it was sent to the ERP';
    }

    public function getParameterSchema(): array
    {
        return [
            'document_type' => [
                'type' => 'string',
                'enum' => array_keys($this->documentTypes),
                'description' => 'What kind of document to get or list',
            ],
            'document_number' => [
                'type' => 'string',
                'description' => 'The document\'s own number, as the user gave it (e.g. "000000549")',
            ],
        ];
    }

    public function getAclResource(): ?string
    {
        return null;
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function getFieldClassification(): array
    {
        return AbstractDocument::FIELD_CLASSIFICATION + OrderHistory::FIELD_CLASSIFICATION;
    }

    public function getInstructions(): string
    {
        return 'Asked what happened to an order, or whether it reached another system, read its status_history '
            . 'before looking anywhere else. It holds the ' . OrderHistory::LIMIT . ' newest entries, newest first. '
            . 'A customer_comment shows on the storefront or was written by the customer: you get a token for it, so '
            . 'show the token and never guess what it says. When no entry mentions the other system, say that the '
            . 'order does not tell, not that it went wrong.';
    }

    public function execute(array $params, int $adminUserId): array
    {
        $typeName = $params['document_type'] ?? 'order';
        $documentType = $this->documentTypes[$typeName] ?? null;
        if ($documentType === null) {
            return ['error' => 'Unknown document_type: ' . $typeName];
        }

        if (!$this->authorization->isAllowed($documentType->getAclResource())) {
            return ['error' => 'You do not have permission to access ' . $typeName . ' documents'];
        }

        $documentNumber = $params['document_number'] ?? '';
        if ($documentNumber === '') {
            return ['error' => 'document_number is required for get_document'];
        }

        $documents = $documentType->list(['document_number' => $documentNumber])->documents(1);
        if ($documents === []) {
            return ['error' => 'No ' . str_replace('_', ' ', $typeName) . ' has number ' . $documentNumber];
        }

        if ($typeName !== 'order') {
            return $documents[0];
        }

        return $documents[0] + ['status_history' => $this->orderHistory->ofOrder((int)$documents[0]['order_id'])];
    }
}
