<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Sales\OrderManager;

use MagoAssistant\Mago\Api\Skill\IrreversibleActionInterface;
use MagoAssistant\Mago\Api\InternalApiClientInterface;
use MagoAssistant\Mago\Api\Tool\ToolError;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;

class CreateShipmentAction implements IrreversibleActionInterface
{
    public function __construct(
        private readonly InternalApiClientInterface $apiClient,
        private readonly SecureAdminUrl $secureAdminUrl,
        private readonly OrderResolver $orderResolver,
        private readonly CustomerNotificationGuard $notificationGuard
    ) {
    }

    public function getName(): string
    {
        return 'create_shipment';
    }

    public function getDescription(): string
    {
        return 'Create a shipment for an order, optionally with tracking information';
    }

    public function getParameterSchema(): array
    {
        return [
            'order_number' => [
                'type' => 'string',
                'description' => 'Order increment ID (e.g. "000000549")',
            ],
            'tracking_number' => [
                'type' => 'string',
                'description' => 'Tracking number for the shipment',
            ],
            'carrier_code' => [
                'type' => 'string',
                'description' => 'Carrier code (e.g. "custom", "dhl", "ups", "fedex", "postnl"). Defaults to "custom"',
            ],
            'carrier_title' => [
                'type' => 'string',
                'description' => 'Carrier display name (e.g. "PostNL", "DHL")',
            ],
            'notify_customer' => [
                'type' => 'boolean',
                'description' => 'Whether to e-mail the shipment to the customer (default: false). '
                    . CustomerNotificationGuard::PARAMETER_RULES,
            ],
            'comment' => [
                'type' => 'string',
                'description' => 'Optional comment to add to the shipment',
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
        // The ack's order number is a linkable id (tokenised); the message may embed it too, which
        // the filter's vault-conceal pass covers.
        return [
            'admin_url' => [PiiClass::TOKENISE, 'url'],
            'success' => [PiiClass::PUBLIC],
            'message' => [PiiClass::PUBLIC],
            'shipment_id' => [PiiClass::TOKENISE, 'shipment'],
            'order_number' => [PiiClass::TOKENISE, 'order'],
        ];
    }

    public function getInstructions(): string
    {
        return 'For European carriers (PostNL, DPD, GLS), use carrier_code "custom" with the carrier_title set to the carrier name. '
            . 'Built-in Magento carrier codes: dhl, ups, fedex, usps, dhlint. '
            . 'Set notify_customer to true only when the user wants the customer to get the shipment e-mail.';
    }

    public function getImpacts(array $params, int $adminUserId): array
    {
        $orderNumber = trim((string)($params['order_number'] ?? ''));
        $orderLabel = $orderNumber !== '' ? ' for order #' . $orderNumber : '';

        $impacts = ['Creates a shipment' . $orderLabel . '; a shipment cannot be deleted.'];
        if (!empty($params['notify_customer'])) {
            $impacts[] = $this->notificationGuard->describeEmail($orderNumber, 'the shipment');
        }

        return $impacts;
    }

    public function execute(array $params, int $adminUserId): array
    {
        $orderNumber = $params['order_number'] ?? '';

        if (empty($orderNumber)) {
            return ToolError::MissingArgument->result();
        }

        if (!$adminUserId) {
            return ['error' => 'Admin user context is required'];
        }

        $order = $this->orderResolver->resolve($orderNumber, $adminUserId);
        if (isset($order['error'])) {
            return $order;
        }

        $entityId = $order['entity_id'];
        $notify = !empty($params['notify_customer']);
        $comment = $params['comment'] ?? '';

        if ($notify) {
            $refusal = $this->notificationGuard->findRefusal(
                (int)$entityId,
                (string)$order['increment_id'],
                CustomerNotificationGuard::KIND_SHIPMENT
            );
            if ($refusal !== null) {
                return $refusal;
            }
        }

        $body = [
            'notify' => $notify,
        ];

        $trackingNumber = $params['tracking_number'] ?? '';
        if (!empty($trackingNumber)) {
            $carrierCode = $params['carrier_code'] ?? 'custom';
            $carrierTitle = $params['carrier_title'] ?? $carrierCode;

            $body['tracks'] = [
                [
                    'track_number' => $trackingNumber,
                    'carrier_code' => $carrierCode,
                    'title' => $carrierTitle,
                ],
            ];
        }

        if (!empty($comment)) {
            $body['comment'] = [
                'comment' => $comment,
            ];
        }

        $result = $this->apiClient->post('order/' . $entityId . '/ship', $body, $adminUserId);

        if (isset($result['error'])) {
            return $result;
        }

        if ($notify) {
            $this->notificationGuard->recordSent((int)$entityId, CustomerNotificationGuard::KIND_SHIPMENT);
        }

        $shipmentId = $result['result'] ?? $result['id'] ?? null;

        return [
            'success' => true,
            'message' => 'Shipment created for order #' . $order['increment_id'],
            'shipment_id' => $shipmentId,
            'order_number' => $order['increment_id'],
            'admin_url' => $this->secureAdminUrl->getUrl('sales/order/view', ['order_id' => $entityId]),
        ];
    }
}
