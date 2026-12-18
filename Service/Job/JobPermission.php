<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Job;

use Magento\Framework\AuthorizationInterface;
use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\JobHandlerInterface;
use MagoAssistant\Mago\Service\Api\InProcess\AccessDeniedException;
use MagoAssistant\Mago\Service\Api\InProcess\AdminAuthorizationFactory;

/**
 * Whether the admin a job runs as may still do its work: the admin must be active and hold every
 * resource the handler needs. Asked when the job is queued and again before every batch.
 */
class JobPermission
{
    public function __construct(
        private readonly AdminAuthorizationFactory $adminAuthorizationFactory
    ) {
    }

    /**
     * Whether an admin may approve this job's proposed changes: approving saves them, so it needs the
     * same permissions as making the change, whoever started the job
     */
    public function mayApprove(Job $job, JobHandlerInterface $handler, AuthorizationInterface $approver): bool
    {
        return array_filter(
            $handler->getRequiredAclResources($job),
            static fn (string $resource): bool => !$approver->isAllowed($resource)
        ) === [];
    }

    public function denialReason(Job $job, JobHandlerInterface $handler): ?string
    {
        try {
            $authorization = $this->adminAuthorizationFactory->create($job->adminUserId);
        } catch (AccessDeniedException) {
            return (string)__('The admin user this job runs as is no longer active.');
        }

        $missing = array_values(array_filter(
            $handler->getRequiredAclResources($job),
            static fn (string $resource): bool => !$authorization->isAllowed($resource)
        ));

        return $missing === []
            ? null
            : (string)__(
                'The admin user this job runs as no longer has the permission it needs (%1).',
                implode(', ', $missing)
            );
    }
}
