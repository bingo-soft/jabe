<?php

namespace Jabe\Impl\JobExecutor;

use Jabe\Impl\Context\Context;
use Jabe\Impl\Interceptor\{
    CommandContext,
    CommandContextListenerInterface
};
use Jabe\Impl\Persistence\Entity\JobEntity;

class JobFailureCollector implements CommandContextListenerInterface
{
    protected $failure;
    protected $job;
    protected $jobId;
    protected $failedActivityId;
    protected ?string $failureStackTrace = null;
    protected ?float $executionStartedAt = null;
    protected bool $completionEventEmitted = false;

    public function __construct(?string $jobId)
    {
        $this->jobId = $jobId;
    }

    public function setFailure(\Throwable $failure): void
    {
        // log failure if not already present
        if ($this->failure === null) {
            $this->failure = $failure;
        }
    }

    public function getFailure(): ?\Throwable
    {
        return $this->failure;
    }

    public function onCommandFailed(CommandContext $commandContext, \Throwable $t): void
    {
        $this->setFailure($t);
        try {
            $trace = null;
            $invocation = Context::getCommandInvocationContext();
            if ($invocation !== null && $invocation->getBpmnStackTrace() !== null) {
                $trace = $invocation->getBpmnStackTrace()->getLastStackTrace();
            }
            $this->failureStackTrace = $trace;
        } catch (\Throwable $ignored) {
        }
    }

    public function onCommandContextClose(CommandContext $commandContext): void
    {
        // ignore
    }

    public function setJob(JobEntity $job): void
    {
        $this->job = $job;
    }

    public function getJob(): JobEntity
    {
        return $this->job;
    }

    public function getJobOrNull(): ?JobEntity
    {
        return $this->job instanceof JobEntity ? $this->job : null;
    }

    public function getFailureStackTrace(): ?string
    {
        return $this->failureStackTrace;
    }

    public function getExecutionStartedAt(): ?float
    {
        return $this->executionStartedAt;
    }

    public function markExecutionStartedAt(?float $startedAt = null): void
    {
        $this->executionStartedAt = $startedAt ?? microtime(true);
    }

    public function isCompletionEventEmitted(): bool
    {
        return $this->completionEventEmitted;
    }

    public function markCompletionEventEmitted(): void
    {
        $this->completionEventEmitted = true;
    }

    public function getJobId(): ?string
    {
        return $this->jobId;
    }

    public function getFailedActivityId(): ?string
    {
        return $this->failedActivityId;
    }

    public function setFailedActivityId(?string $activityId): void
    {
        $this->failedActivityId = $activityId;
    }
}
