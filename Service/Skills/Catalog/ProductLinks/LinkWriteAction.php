<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\ProductLinks;

use MagoAssistant\Mago\Api\Skill\CautionedActionInterface;
use MagoAssistant\Mago\Api\Skill\ValidatingActionInterface;
use MagoAssistant\Mago\Service\Tool\PlannedWrite;
use MagoAssistant\Mago\Service\Tool\WritePlannerInterface;

abstract class LinkWriteAction implements CautionedActionInterface, ValidatingActionInterface, WritePlannerInterface
{
    public function __construct(
        protected readonly LinkPlanner $planner,
        private readonly ProductLinkGatewayInterface $gateway,
        protected readonly ChangeLines $changeLines
    ) {
    }

    abstract protected function plan(LinkRequest $request): LinkPlan;

    /** @return list<string> */
    abstract protected function lines(LinkPlan $plan): array;

    /** @return array<string, mixed> */
    abstract protected function success(LinkChangeSet $changes): array;

    public function findRefusal(array $params): ?array
    {
        $refusal = $this->plan(LinkRequest::fromParams($params))->refusal();

        return $refusal === null ? null : ['error' => $refusal];
    }

    public function getCautions(array $params, int $adminUserId): array
    {
        return $this->planWrite($params)->impacts;
    }

    public function execute(array $params, int $adminUserId): array
    {
        return $this->planWrite($params)->execute();
    }

    public function planWrite(array $input): PlannedWrite
    {
        $plan = $this->plan(LinkRequest::fromParams($input));
        if ($plan->refusal() !== null) {
            return PlannedWrite::refused($plan->refusal(), $plan->changeCount);
        }

        $changes = $plan->changes();
        return PlannedWrite::ready(
            $changes->fingerprint($this->getName()),
            $this->lines($plan),
            fn (): array => $this->apply($changes),
            $plan->changeCount
        );
    }

    /** @return array<string, mixed> */
    private function apply(LinkChangeSet $changes): array
    {
        try {
            $this->gateway->apply($changes);
        } catch (LinkWriteFailedException $exception) {
            return ['error' => $exception->getMessage()];
        }

        return $this->success($changes);
    }
}
