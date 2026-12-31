<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Sales\OrderManager;

use Magento\Framework\AuthorizationInterface;
use MagoAssistant\Mago\Api\Skill\ActionInterface;
use MagoAssistant\Mago\Api\Tool\ToolError;
use MagoAssistant\Mago\Service\Skills\Sales\OrderManager\Document\AbstractDocument;
use MagoAssistant\Mago\Service\Skills\Sales\OrderManager\Document\OrderLines;

class GetDocumentAction implements ActionInterface
{
    public function __construct(
        private readonly AuthorizationInterface $authorization,
        private readonly OrderLines $orderLines,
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
            . 'its lines: sku, name, qty_ordered, price and row_total per product';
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
        return AbstractDocument::FIELD_CLASSIFICATION + OrderLines::FIELD_CLASSIFICATION;
    }

    public function getInstructions(): string
    {
        return 'An order lists at most ' . OrderLines::LIMIT . ' lines; lines_not_shown says how many more it has. '
            . 'For what one customer bought across orders, use sales_data customer_products instead of getting '
            . 'their orders one by one.';
    }

    public function execute(array $params, int $adminUserId): array
    {
        $typeName = $params['document_type'] ?? 'order';
        $documentType = $this->documentTypes[$typeName] ?? null;
        if ($documentType === null) {
            return ['error' => 'Unknown document_type: ' . $typeName];
        }

        if (!$this->authorization->isAllowed($documentType->getAclResource())) {
            return [
                'error_code' => ToolError::AccessDenied->value,
                'error' => 'You do not have permission to access ' . $typeName . ' documents',
            ];
        }

        $documentNumber = $params['document_number'] ?? '';
        if ($documentNumber === '') {
            return ['error' => 'document_number is required for get_document'];
        }

        $documents = $documentType->list(['document_number' => $documentNumber])->documents(1);
        if ($documents === []) {
            return ToolError::NotFound->result();
        }

        if ($typeName !== 'order') {
            return $documents[0];
        }

        return $documents[0] + $this->orderLines->ofOrder((int)$documents[0]['order_id']);
    }
}
