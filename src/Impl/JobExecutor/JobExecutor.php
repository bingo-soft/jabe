<?php

namespace Jabe\Impl\JobExecutor;

use Ramsey\Uuid\Uuid;
use Jabe\Impl\{
    ProcessEngineImpl,
    ProcessEngineLogger
};
use Jabe\Impl\Interceptor\{
    CommandInterface,
    CommandExecutorInterface
};
use Jabe\Management\Metrics;
use Jabe\Impl\Util\ClassNameUtil;
use Concurrent\RunnableInterface;
use Concurrent\Worker\InterruptibleProcess;

abstract class JobExecutor
{
    //private final static JobExecutorLogger LOG = ProcessEngineLogger.JOB_EXECUTOR_LOGGER;

    protected $name;
    protected $processEngines = [];
    protected $acquireJobsCmdFactory;
    protected $acquireJobsRunnable;
    protected $rejectedJobsHandler;
    protected $jobAcquisitionThread;

    protected bool $isAutoActivate = false;
    protected int $maxJobsPerAcquisition = 3;

    // waiting when job acquisition is idle
    public const WAIT_TIME_IN_MILLIS = 5 * 1000;
    protected int $waitTimeInMillis = self::WAIT_TIME_IN_MILLIS;
    protected int $waitIncreaseFactor = 2;
    protected int $maxWait = 30 * 1000;

    // backoff when job acquisition fails to lock all jobs
    protected int $backoffTimeInMillis = 0;
    protected int $maxBackoff = 0;

    /**
     * The number of job acquisition cycles without locking failures
     * until the backoff level is reduced.
     */
    protected int $backoffDecreaseThreshold = 100;

    protected $lockOwner;
    protected int $lockTimeInMillis = 5 * 30 * 1000;

    /**
     * @var callable|null
     */
    protected $jobExecutionBootstrap = null;

    protected $state = [];

    public const ACQUISITION_MAX_AGE_ENV = 'JOB_EXECUTOR_ACQUISITION_MAX_AGE';

    /**
     * @var AcquisitionLiveness
     */
    protected $acquisitionLiveness;
    protected ?int $lastAcquisitionDiagnosticLogAt = null;

    public function __construct(...$args)
    {
        $className = ClassNameUtil::getClassNameWithoutPackage(get_class($this));
        $this->name = "JobExecutor[$className]";
        $this->lockOwner = Uuid::uuid1();
        $this->acquisitionLiveness = new AcquisitionLiveness($this->resolveAcquisitionMaxAgeInMillis());
        if (!empty($args)) {
            $this->state = $args;
        }
    }

    protected function resolveAcquisitionMaxAgeInMillis(): int
    {
        $configured = getenv(self::ACQUISITION_MAX_AGE_ENV);
        if ($configured !== false && is_numeric($configured) && (int) $configured > 0) {
            return (int) $configured * 1000;
        }
        return AcquisitionLiveness::DEFAULT_MAX_AGE_IN_MILLIS;
    }

    public function getState(): array
    {
        return $this->state;
    }

    public function start(): void
    {
        if ($this->state[0]->get()) {
            return;
        }
        //LOG.startingUpJobExecutor(getClass().getName());
        $this->ensureInitialization();
        $this->startExecutingJobs();
        $this->state[0]->set(1);
    }

    public function shutdown(): void
    {
        if (!$this->state[0]->get()) {
            return;
        }
        //LOG.shuttingDownTheJobExecutor(getClass().getName());
        $this->acquireJobsRunnable->stop();
        $this->stopExecutingJobs();
        $this->ensureCleanup();
        $this->acquisitionLiveness->markStopped();
        $this->state[0]->set(0);
    }

    protected function ensureInitialization(): void
    {
        if ($this->acquireJobsCmdFactory === null) {
            $this->acquireJobsCmdFactory =  new DefaultAcquireJobsCommandFactory($this);
        }
        $this->acquireJobsRunnable = new SequentialJobAcquisitionRunnable($this, ...$this->state);
    }

    protected function ensureCleanup(): void
    {
        $this->acquireJobsCmdFactory = null;
        $this->acquireJobsRunnable = null;
    }

    public function jobWasAdded(): void
    {
    }

    public function registerProcessEngine(ProcessEngineImpl $processEngine): void
    {
        $this->processEngines[] = $processEngine;

        // when we register the first process engine, start the jobexecutor
        if (count($this->processEngines) == 1 && $this->isAutoActivate) {
            $this->start();
        }
    }

    public function unregisterProcessEngine(ProcessEngineImpl $processEngine): void
    {
        //processEngines.remove(processEngine);
        foreach ($this->processEngines as $key => $engine) {
            if ($engine == $processEngine) {
                unset($this->processEngines[$key]);
                break;
            }
        }

        // if we unregister the last process engine, auto-shutdown the jobexecutor
        if (empty($this->processEngines) && $this->state[0]->get()) {
            $this->shutdown();
        }
    }

    abstract protected function startExecutingJobs(...$args): void;
    abstract protected function stopExecutingJobs(): void;
    abstract public function executeJobs(array $jobIds, ?ProcessEngineImpl $processEngine = null, ...$args): void;

    /**
     * Deprecated: use {@link #executeJobs(List, ProcessEngineImpl)} instead
     * @param jobIds
     */
    /*public function executeJobs(array $jobIds, ?ProcessEngineImpl $processEngine = null): void
    {
        if ($processEngine === null && !empty($this->processEngines)) {
            $this->executeJobs($jobIds, $this->processEngines[0]);
        }
    }*/

    public function logAcquisitionAttempt(ProcessEngineImpl $engine): void
    {
        if ($engine->getProcessEngineConfiguration()->isMetricsEnabled()) {
            $engine->getProcessEngineConfiguration()
                ->getMetricsRegistry()
                ->markOccurrence(Metrics::JOB_ACQUISITION_ATTEMPT);
        }
    }

    public function logAcquiredJobs(?ProcessEngineImpl $engine, int $numJobs): void
    {
        if ($engine !== null && $engine->getProcessEngineConfiguration()->isMetricsEnabled()) {
            $engine->getProcessEngineConfiguration()
                ->getMetricsRegistry()
                ->markOccurrence(Metrics::JOB_ACQUIRED_SUCCESS, $numJobs);
        }
    }

    public function logAcquisitionFailureJobs(?ProcessEngineImpl $engine, int $numJobs): void
    {
        if ($engine !== null && $engine->getProcessEngineConfiguration()->isMetricsEnabled()) {
            $engine->getProcessEngineConfiguration()
                ->getMetricsRegistry()
                ->markOccurrence(Metrics::JOB_ACQUIRED_FAILURE, $numJobs);
        }
    }

    public function logRejectedExecution(ProcessEngineImpl $engine, int $numJobs): void
    {
        if ($engine !== null && $engine->getProcessEngineConfiguration()->isMetricsEnabled()) {
            $engine->getProcessEngineConfiguration()
                ->getMetricsRegistry()
                ->markOccurrence(Metrics::JOB_EXECUTION_REJECTED, $numJobs);
        }
    }

    // getters and setters //////////////////////////////////////////////////////
    public function getProcessEngines(): array
    {
        return $this->processEngines;
    }

    /**
     * Must return an iterator of registered process engines
     * that is independent of concurrent modifications
     * to the underlying data structure of engines.
     */
    public function engineIterator(): array
    {
        // a CopyOnWriteArrayList's iterator is safe in the presence
        // of modifications
        return $this->processEngines;
    }

    public function hasRegisteredEngine(ProcessEngineImpl $engine): bool
    {
        return in_array($engine, $this->processEngines);
    }

    /**
     * Deprecated: use {@link #getProcessEngines()} instead
     */
    public function getCommandExecutor(): ?CommandExecutorInterface
    {
        if (empty($this->processEngines)) {
            return null;
        } else {
            return $this->processEngines[0]->getProcessEngineConfiguration()->getCommandExecutorTxRequired();
        }
    }

    /**
     * Deprecated: use {@link #registerProcessEngine(ProcessEngineImpl)} instead
     * @param commandExecutorTxRequired
     */
    public function setCommandExecutor(CommandExecutorInterface $commandExecutorTxRequired): void
    {
    }

    public function getWaitTimeInMillis(): int
    {
        return $this->waitTimeInMillis;
    }

    public function setWaitTimeInMillis(int $waitTimeInMillis): void
    {
        $this->waitTimeInMillis = $waitTimeInMillis;
    }

    public function getBackoffTimeInMillis(): int
    {
        return $this->backoffTimeInMillis;
    }

    public function setBackoffTimeInMillis(int $backoffTimeInMillis): void
    {
        $this->backoffTimeInMillis = $backoffTimeInMillis;
    }

    public function getLockTimeInMillis(): int
    {
        return $this->lockTimeInMillis;
    }

    public function setLockTimeInMillis(int $lockTimeInMillis): void
    {
        $this->lockTimeInMillis = $lockTimeInMillis;
    }

    public function getLockOwner(): ?string
    {
        return $this->lockOwner;
    }

    public function setLockOwner(?string $lockOwner): void
    {
        $this->lockOwner = $lockOwner;
    }

    public function isAutoActivate(): bool
    {
        return $this->isAutoActivate;
    }

    public function setProcessEngines(array $processEngines): void
    {
        $this->processEngines = $processEngines;
    }

    public function setAutoActivate(bool $isAutoActivate): void
    {
        $this->isAutoActivate = $isAutoActivate;
    }

    public function getMaxJobsPerAcquisition(): int
    {
        return $this->maxJobsPerAcquisition;
    }

    public function setMaxJobsPerAcquisition(int $maxJobsPerAcquisition): void
    {
        $this->maxJobsPerAcquisition = $maxJobsPerAcquisition;
    }

    public function getWaitIncreaseFactor(): float
    {
        return $this->waitIncreaseFactor;
    }

    public function setWaitIncreaseFactor(float $waitIncreaseFactor): void
    {
        $this->waitIncreaseFactor = $waitIncreaseFactor;
    }

    public function getMaxWait(): int
    {
        return $this->maxWait;
    }

    public function setMaxWait(int $maxWait): void
    {
        $this->maxWait = $maxWait;
    }

    public function getMaxBackoff(): int
    {
        return $this->maxBackoff;
    }

    public function setMaxBackoff(int $maxBackoff): void
    {
        $this->maxBackoff = $maxBackoff;
    }

    public function getBackoffDecreaseThreshold(): int
    {
        return $this->backoffDecreaseThreshold;
    }

    public function setBackoffDecreaseThreshold(int $backoffDecreaseThreshold): void
    {
        $this->backoffDecreaseThreshold = $backoffDecreaseThreshold;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function getAcquireJobsCmd(int $numJobs): CommandInterface
    {
        return $this->acquireJobsCmdFactory->getCommand($numJobs);
    }

    public function getAcquireJobsCmdFactory(): AcquireJobsCommandFactoryInterface
    {
        return $this->acquireJobsCmdFactory;
    }

    public function setAcquireJobsCmdFactory(AcquireJobsCommandFactoryInterface $acquireJobsCmdFactory): void
    {
        $this->acquireJobsCmdFactory = $acquireJobsCmdFactory;
    }

    public function isActive(): bool
    {
        return $this->state[0]->get();
    }

    public function isAcquisitionAlive(): bool
    {
        if (!$this->isActive() || !$this->acquisitionLiveness->isAlive()) {
            return false;
        }
        $pid = $this->acquisitionLiveness->getPid();
        if ($pid !== null && !$this->isProcessAlive($pid)) {
            return false;
        }
        return true;
    }

    protected function isProcessAlive(int $pid): bool
    {
        if (!function_exists('posix_kill')) {
            return true;
        }
        return @posix_kill($pid, 0);
    }

    public function getAcquisitionPid(): ?int
    {
        return $this->acquisitionLiveness->getPid();
    }

    public function getAcquisitionState(): int
    {
        return $this->acquisitionLiveness->getState();
    }

    public function getAcquisitionStateName(): string
    {
        return $this->acquisitionLiveness->getStateName();
    }

    public function getAcquisitionPhase(): int
    {
        return $this->acquisitionLiveness->getPhase();
    }

    public function getAcquisitionPhaseName(): string
    {
        return $this->acquisitionLiveness->getPhaseName();
    }

    public function isAcquisitionProcessAlive(): bool
    {
        $pid = $this->acquisitionLiveness->getPid();
        return $pid !== null && $this->isProcessAlive($pid);
    }

    /**
     * @return int|null Unix timestamp in milliseconds of the last acquisition heartbeat.
     */
    public function getLastAcquisitionAt(): ?int
    {
        return $this->acquisitionLiveness->getLastHeartbeatAt();
    }

    public function getAcquisitionLastCycleStartedAt(): ?int
    {
        return $this->acquisitionLiveness->getLastCycleStartedAt();
    }

    public function getAcquisitionLastCycleFinishedAt(): ?int
    {
        return $this->acquisitionLiveness->getLastCycleFinishedAt();
    }

    public function getAcquisitionLastErrorAt(): ?int
    {
        return $this->acquisitionLiveness->getLastErrorAt();
    }

    public function getAcquisitionAgeInMillis(?int $now = null): ?int
    {
        return $this->acquisitionLiveness->getAgeInMillis($now);
    }

    public function getAcquisitionMaxAgeInMillis(): int
    {
        return $this->acquisitionLiveness->getMaxAgeInMillis();
    }

    public function setAcquisitionMaxAgeInMillis(int $maxAgeInMillis): void
    {
        $this->acquisitionLiveness->setMaxAgeInMillis($maxAgeInMillis);
    }

    public function recordAcquisitionHeartbeat(): void
    {
        $this->acquisitionLiveness->recordHeartbeat();
    }

    public function recordAcquisitionPhase(int $phase): void
    {
        $this->acquisitionLiveness->recordPhase($phase);
    }

    public function recordAcquisitionCycleStarted(?int $now = null): void
    {
        $this->acquisitionLiveness->recordCycleStarted($now);
    }

    public function recordAcquisitionCycleFinished(?int $now = null): void
    {
        $this->acquisitionLiveness->recordCycleFinished($now);
    }

    public function recordAcquisitionError(?int $now = null): void
    {
        $this->acquisitionLiveness->recordError($now);
    }

    public function reportAcquisitionFailure(\Throwable $throwable): void
    {
        $this->acquisitionLiveness->recordError();
        $this->logAcquisitionDiagnostic('acquisition_failed', [
            'pid' => getmypid(),
            'state' => $this->acquisitionLiveness->getStateName(),
            'phase' => $this->acquisitionLiveness->getPhaseName(),
            'error_class' => get_class($throwable),
            'message' => $throwable->getMessage(),
        ], true);
    }

    protected function logAcquisitionDiagnostic(string $event, array $fields = [], bool $rateLimit = false): void
    {
        try {
            if (!defined('STDERR')) {
                return;
            }
            $now = AcquisitionLiveness::nowInMillis();
            if ($rateLimit && $this->lastAcquisitionDiagnosticLogAt !== null
                && ($now - $this->lastAcquisitionDiagnosticLogAt) < 60000
            ) {
                return;
            }
            if ($rateLimit) {
                $this->lastAcquisitionDiagnosticLogAt = $now;
            }
            $parts = ['jabe.job_executor', 'event=' . self::formatAcquisitionDiagnosticValue($event)];
            foreach ($fields as $key => $value) {
                if ($value === null || $value === '') {
                    continue;
                }
                $parts[] = $key . '=' . self::formatAcquisitionDiagnosticValue($value);
            }
            fwrite(STDERR, implode(' ', $parts) . PHP_EOL);
        } catch (\Throwable $ignored) {
        }
    }

    private static function formatAcquisitionDiagnosticValue($value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (!is_scalar($value)) {
            return get_debug_type($value);
        }
        $text = (string) $value;
        $text = preg_replace(
            '/((?:password|passwd|token|secret|credential|authorization|cookie|api[_-]?key|variables|payload)\s*[=:]\s*)\S+/i',
            '$1[redacted]',
            $text
        ) ?? $text;
        $text = str_replace(["\r", "\n", "\t"], ['\\r', '\\n', '\\t'], $text);
        $text = function_exists('mb_substr') ? mb_substr($text, 0, 512, 'UTF-8') : substr($text, 0, 512);
        if (preg_match('/^[A-Za-z0-9_.:\/-]+$/', $text)) {
            return $text;
        }
        return '"' . addcslashes($text, "\\\"") . '"';
    }

    public function getRejectedJobsHandler(): ?RejectedJobsHandlerInterface
    {
        return $this->rejectedJobsHandler;
    }

    public function setRejectedJobsHandler(RejectedJobsHandlerInterface $rejectedJobsHandler): void
    {
        $this->rejectedJobsHandler = $rejectedJobsHandler;
    }

    protected function startJobAcquisitionThread(...$args): void
    {
        if ($this->jobAcquisitionThread === null) {
            $jobs = $this->acquireJobsRunnable;
            $this->acquisitionLiveness->reset();
            $this->jobAcquisitionThread = new InterruptibleProcess(function ($process) use ($jobs, $args) {
                $this->acquisitionLiveness->markRunning();
                $this->logAcquisitionDiagnostic('acquisition_started', [
                    'pid' => getmypid(),
                    'max_age_ms' => $this->acquisitionLiveness->getMaxAgeInMillis(),
                ]);
                $failed = false;
                try {
                    $jobs->run($process, ...$args);
                } catch (\Throwable $throwable) {
                    $failed = true;
                    $this->reportAcquisitionFailure($throwable);
                } finally {
                    $lastPhase = $this->acquisitionLiveness->getPhaseName();
                    $this->acquisitionLiveness->markStopped();
                    $this->logAcquisitionDiagnostic('acquisition_stopped', [
                        'pid' => getmypid(),
                        'reason' => $failed ? 'failed' : 'stopped',
                        'phase' => $lastPhase,
                    ]);
                }
            });
            $pid = $this->jobAcquisitionThread->start();
            if (is_int($pid) && $pid > 0) {
                $this->acquisitionLiveness->markProcessSpawned($pid);
            } elseif (($runningPid = $this->jobAcquisitionThread->getPid()) !== null) {
                $this->acquisitionLiveness->markProcessSpawned((int) $runningPid);
            }
        }
    }

    protected function stopJobAcquisitionThread(): void
    {
        while (InterruptibleProcess::wait(0)) {
        }
        $this->acquisitionLiveness->markStopped();
        $this->jobAcquisitionThread = null;
    }

    public function getAcquireJobsRunnable(): AcquireJobsRunnable
    {
        return $this->acquireJobsRunnable;
    }

    public function getExecuteJobsRunnable(array $jobIds, ProcessEngineImpl $processEngine): RunnableInterface
    {
        return new ExecuteJobsRunnable($jobIds, $processEngine, $this->jobExecutionBootstrap);
    }

    public function setJobExecutionBootstrap(?callable $jobExecutionBootstrap): void
    {
        $this->jobExecutionBootstrap = $jobExecutionBootstrap;
    }

    public function getJobExecutionBootstrap(): ?callable
    {
        return $this->jobExecutionBootstrap;
    }
}
