<?php

namespace Jabe\Impl\JobExecutor;

use Jabe\Impl\Interceptor\{
    CommandInterface,
    CommandContext
};
use Jabe\Impl\Journal\JournalEventEmitter;
use Jabe\Impl\Journal\JournalEventSanitizer;
use Jabe\Management\Metrics;

class SuccessfulJobListener implements CommandInterface
{
    protected $jobFailureCollector;

    public function __construct(?JobFailureCollector $jobFailureCollector = null)
    {
        $this->jobFailureCollector = $jobFailureCollector;
    }

    public function setJobFailureCollector(?JobFailureCollector $jobFailureCollector): void
    {
        $this->jobFailureCollector = $jobFailureCollector;
    }

    public function execute(CommandContext $commandContext, ...$args)
    {
        $this->logJobSuccess($commandContext);
        $this->emitJournalSuccess($commandContext);
        return null;
    }

    protected function emitJournalSuccess(CommandContext $commandContext): void
    {
        try {
            if ($this->jobFailureCollector === null || $this->jobFailureCollector->isCompletionEventEmitted()) {
                return;
            }
            $configuration = $commandContext->getProcessEngineConfiguration();
            if (!JournalEventEmitter::isEnabled($configuration)) {
                return;
            }
            $job = $this->jobFailureCollector->getJobOrNull();
            $payload = JournalEventEmitter::jobPayload($job, [
                'status' => 'success',
                'duration_ms' => JournalEventSanitizer::durationMs($this->jobFailureCollector->getExecutionStartedAt()),
                'timestamp' => JournalEventSanitizer::nowUtc(),
            ]);
            if (!isset($payload['job_id'])) {
                $payload['job_id'] = $this->jobFailureCollector->getJobId();
            }
            JournalEventEmitter::emit($configuration, 'job.execution.completed', $payload);
            $this->jobFailureCollector->markCompletionEventEmitted();
        } catch (\Throwable $ignored) {
        }
    }

    protected function logJobSuccess(CommandContext $commandContext): void
    {
        if ($commandContext->getProcessEngineConfiguration()->isMetricsEnabled()) {
            $commandContext->getProcessEngineConfiguration()
            ->getMetricsRegistry()
            ->markOccurrence(Metrics::JOB_SUCCESSFUL);
        }
    }

    public function isRetryable(): bool
    {
        return false;
    }
}
