<?php

namespace Jabe\Impl\JobExecutor;

use Jabe\OptimisticLockingException;
use Jabe\Impl\ProcessEngineLogger;
use Jabe\Impl\Cfg\ProcessEngineConfigurationImpl;
use Jabe\Impl\Cmd\ExecuteJobsCmd;
use Jabe\Impl\Context\Context;
use Jabe\Impl\Interceptor\{
    CommandInterface,
    CommandExecutorInterface,
    ProcessDataContext
};
use Jabe\Impl\Journal\JournalEventEmitter;
use Jabe\Impl\Journal\JournalEventSanitizer;

class ExecuteJobHelper
{
    //private static final JobExecutorLogger LOG = ProcessEngineLogger.JOB_EXECUTOR_LOGGER;

    public static $LOGGING_HANDLER;

    public function __construct()
    {
        self::ensureLoggingHandlerInitialized();
    }

    private static function ensureLoggingHandlerInitialized(): void
    {
        if (self::$LOGGING_HANDLER === null) {
            self::$LOGGING_HANDLER = new class () implements ExceptionLoggingHandlerInterface {
                public function exceptionWhileExecutingJob(?string $jobId, \Throwable $exception): void
                {
                    // Default behavior, just log exception
                    //LOG.exceptionWhileExecutingJob(jobId, exception);
                }
            };
        }
    }

    public static function loggingHandler(): ExceptionLoggingHandlerInterface
    {
        self::ensureLoggingHandlerInitialized();
        return self::$LOGGING_HANDLER;
    }

    public static function executeJob(
        ?string $nextJobId,
        CommandExecutorInterface $commandExecutor,
        ?JobFailureCollector $jobFailureCollector = null,
        ?CommandInterface $cmd = null,
        ?ProcessEngineConfigurationImpl $configuration = null,
        ...$args
    ): void {
        self::executeJobWithFailurePolicy(
            $nextJobId,
            $commandExecutor,
            $jobFailureCollector,
            $cmd,
            $configuration,
            true,
            ...$args
        );
    }

    public static function executeJobInWorker(
        ?string $nextJobId,
        CommandExecutorInterface $commandExecutor,
        ?JobFailureCollector $jobFailureCollector = null,
        ?CommandInterface $cmd = null,
        ?ProcessEngineConfigurationImpl $configuration = null,
        ...$args
    ): void {
        self::executeJobWithFailurePolicy(
            $nextJobId,
            $commandExecutor,
            $jobFailureCollector,
            $cmd,
            $configuration,
            false,
            ...$args
        );
    }

    protected static function executeJobWithFailurePolicy(
        ?string $nextJobId,
        CommandExecutorInterface $commandExecutor,
        ?JobFailureCollector $jobFailureCollector,
        ?CommandInterface $cmd,
        ?ProcessEngineConfigurationImpl $configuration,
        bool $rethrowHandledJobFailure,
        ...$args
    ): void {
        if ($jobFailureCollector === null) {
            $jobFailureCollector = new JobFailureCollector($nextJobId);
        }
        if ($cmd === null) {
            $cmd = new ExecuteJobsCmd($nextJobId, $jobFailureCollector);
        }
        $effectiveConfiguration = self::resolveConfiguration($configuration);
        if ($jobFailureCollector->getExecutionStartedAt() === null) {
            self::emitJobStarted($effectiveConfiguration, $nextJobId, $jobFailureCollector);
        }

        $jobExecutionFailure = null;
        try {
            $commandExecutor->execute($cmd, ...$args);
        } catch (\Throwable $exception) {
            self::handleJobFailure($nextJobId, $jobFailureCollector, $exception);
            $jobExecutionFailure = $exception;
        } finally {
            // preserve MDC properties before listener invocation and clear MDC for job listener
            $processDataContext = null;
            if ($configuration !== null) {
                $processDataContext = new ProcessDataContext($configuration, true);
                $processDataContext->clearMdc();
            }
            // invoke job listener
            $listenerCompleted = false;
            try {
                self::invokeJobListener($commandExecutor, $jobFailureCollector);
                $listenerCompleted = true;
            } finally {
                self::emitJobTerminalEvents($effectiveConfiguration, $jobFailureCollector, $jobExecutionFailure);
            }
            /*
            * reset MDC properties after successful listener invocation,
            * in case of an exception in the listener the logging context
            * of the listener is preserved and used from here on
            */
            if ($listenerCompleted && $processDataContext !== null) {
                $processDataContext->updateMdcFromCurrentValues();
            }
        }

        if ($jobExecutionFailure !== null && $rethrowHandledJobFailure) {
            throw $jobExecutionFailure;
        }
    }

    protected static function invokeJobListener(CommandExecutorInterface $commandExecutor, JobFailureCollector $jobFailureCollector): void
    {
        if ($jobFailureCollector->getJobId() !== null) {
            if ($jobFailureCollector->getFailure() !== null) {
                //the failed job listener is responsible for decrementing the retries and logging the exception to the DB.
                $failedJobListener = self::createFailedJobListener($commandExecutor, $jobFailureCollector);

                $exception = self::callFailedJobListenerWithRetries($commandExecutor, $failedJobListener);
                if ($exception !== null) {
                    throw $exception;
                }
            } else {
                $successListener = self::createSuccessfulJobListener($commandExecutor);
                if (method_exists($successListener, 'setJobFailureCollector')) {
                    $successListener->setJobFailureCollector($jobFailureCollector);
                }
                $commandExecutor->execute($successListener);
            }
        }
    }

    /**
     * Calls FailedJobListener, in case of OptimisticLockException retries configured amount of times.
     *
     * @return exception or null if succeeded
     */
    protected static function callFailedJobListenerWithRetries(CommandExecutorInterface $commandExecutor, FailedJobListener $failedJobListener): ?\Throwable
    {
        do {
            try {
                $commandExecutor->execute($failedJobListener);
                return null;
            } catch (\Throwable $ex) {
                $failedJobListener->incrementCountRetries();
            }
        } while ($failedJobListener->getRetriesLeft() > 0);

        return $ex;
    }

    protected static function handleJobFailure(?string $nextJobId, JobFailureCollector $jobFailureCollector, \Throwable $exception): void
    {
        $jobFailureCollector->setFailure($exception);
    }

    protected static function createFailedJobListener(CommandExecutorInterface $commandExecutor, JobFailureCollector $jobFailureCollector): FailedJobListener
    {
        return new FailedJobListener($commandExecutor, $jobFailureCollector);
    }

    protected static function createSuccessfulJobListener(CommandExecutorInterface $commandExecutor): SuccessfulJobListener
    {
        return new SuccessfulJobListener();
    }

    private static function resolveConfiguration(?ProcessEngineConfigurationImpl $configuration): ?ProcessEngineConfigurationImpl
    {
        if ($configuration !== null) {
            return $configuration;
        }
        try {
            return Context::getProcessEngineConfiguration();
        } catch (\Throwable $ignored) {
            return null;
        }
    }

    private static function emitJobStarted(?ProcessEngineConfigurationImpl $configuration, ?string $jobId, JobFailureCollector $collector): void
    {
        try {
            $collector->markExecutionStartedAt(microtime(true));
            if (!JournalEventEmitter::isEnabled($configuration)) {
                return;
            }
            $job = $collector->getJobOrNull();
            $payload = JournalEventEmitter::jobPayload($job);
            if (!isset($payload['job_id']) && $jobId !== null) {
                $payload['job_id'] = $jobId;
            }
            $payload['status'] = 'running';
            $payload['timestamp'] = JournalEventSanitizer::nowUtc();
            JournalEventEmitter::emit($configuration, 'job.execution.started', $payload);
        } catch (\Throwable $ignored) {
        }
    }

    private static function emitJobTerminalEvents(?ProcessEngineConfigurationImpl $configuration, JobFailureCollector $collector, ?\Throwable $failure): void
    {
        try {
            if ($collector->isCompletionEventEmitted() || !JournalEventEmitter::isEnabled($configuration)) {
                return;
            }
            $job = $collector->getJobOrNull();
            $duration = JournalEventSanitizer::durationMs($collector->getExecutionStartedAt());
            if ($failure === null) {
                $payload = JournalEventEmitter::jobPayload($job, [
                    'status' => 'success',
                    'duration_ms' => $duration,
                    'timestamp' => JournalEventSanitizer::nowUtc(),
                ]);
                JournalEventEmitter::emit($configuration, 'job.execution.completed', $payload);
                $collector->markCompletionEventEmitted();
                return;
            }

            $error = JournalEventEmitter::errorPayload($failure, $collector->getFailureStackTrace());
            $payload = JournalEventEmitter::jobPayload($job, [
                'status' => 'failure',
                'duration_ms' => $duration,
                'timestamp' => JournalEventSanitizer::nowUtc(),
                'error' => $error,
            ]);
            JournalEventEmitter::emit($configuration, 'job.execution.failed', $payload);

            if ($job !== null) {
                if ($job->getRetries() > 0) {
                    $retryPayload = JournalEventEmitter::jobPayload($job, [
                        'status' => 'warning',
                        'timestamp' => JournalEventSanitizer::nowUtc(),
                    ]);
                    JournalEventEmitter::emit($configuration, 'job.retry', $retryPayload);
                } else {
                    $incidentPayload = JournalEventEmitter::jobPayload($job, [
                        'status' => 'failure',
                        'timestamp' => JournalEventSanitizer::nowUtc(),
                        'error' => $error,
                    ]);
                    JournalEventEmitter::emit($configuration, 'job.incident', $incidentPayload);
                }
            }
            $collector->markCompletionEventEmitted();
        } catch (\Throwable $ignored) {
        }
    }
}
