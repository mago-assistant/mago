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
        private readonly LinkPlanner $planner,
        private readonly ProductLinkGatewayInterface $gateway,
        protected readonly ChangeLines $changeLines
    ) {
    }

    abstract protected function plan(LinkRequest $request, LinkPlanner $planner): LinkPlan;

    /** @return list<string> */
    abstract protected function lines(LinkPlan $plan): array;

    /** @return array<string, mixed> */
    abstract protected function success(LinkChangeSet $changes): array;

    public function findRefusal(array $params): ?array
    {
        $refusal = $this->plan(LinkRequest::fromParams($params), $this->planner)->refusal();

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

    public function planWrite(array $input, array $earlier = []): PlannedWrite
    {
        $plan = $this->plan(LinkRequest::fromParams($input), $this->planner->after(...$this->linkChanges($earlier)));
        if ($plan->refusal() !== null) {
            return PlannedWrite::refused($plan->refusal(), $plan->changeCount);
        }

        $changes = $plan->changes();
        return PlannedWrite::ready(
            $changes->fingerprint($this->getName()),
            $this->lines($plan),
            fn (): array => $this->apply($changes),
            $changes,
            $plan->changeCount
        );
    }

    /**
     * @param array<int, PlannedWrite> $writes
     * @return list<LinkChangeSet>
     */
    private function linkChanges(array $writes): array
    {
        return array_values(array_filter(
            array_map(static fn (PlannedWrite $write): ?object => $write->changes, $writes),
            static fn (?object $changes): bool => $changes instanceof LinkChangeSet
        ));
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
