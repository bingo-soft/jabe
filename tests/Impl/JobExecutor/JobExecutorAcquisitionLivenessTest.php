<?php

namespace Tests\Impl\JobExecutor;

use Jabe\Impl\JobExecutor\JobExecutor;
use Jabe\Impl\JobExecutor\AcquisitionLiveness;
use Jabe\Impl\ProcessEngineImpl;
use PHPUnit\Framework\TestCase;

class JobExecutorAcquisitionLivenessTest extends TestCase
{
    private function withMaxAgeEnv(?string $value, callable $callback): void
    {
        $previous = getenv(JobExecutor::ACQUISITION_MAX_AGE_ENV);
        if ($value === null) {
            putenv(JobExecutor::ACQUISITION_MAX_AGE_ENV);
        } else {
            putenv(JobExecutor::ACQUISITION_MAX_AGE_ENV . '=' . $value);
        }
        try {
            $callback();
        } finally {
            if ($previous === false) {
                putenv(JobExecutor::ACQUISITION_MAX_AGE_ENV);
            } else {
                putenv(JobExecutor::ACQUISITION_MAX_AGE_ENV . '=' . $previous);
            }
        }
    }

    public function testDefaultMaxAgeIsNinetySeconds(): void
    {
        $this->withMaxAgeEnv(null, function (): void {
            $executor = new TestableAcquisitionJobExecutor();
            $this->assertSame(90000, $executor->getAcquisitionMaxAgeInMillis());
        });
    }

    public function testMaxAgeCanBeConfiguredByEnvironment(): void
    {
        $this->withMaxAgeEnv('120', function (): void {
            $executor = new TestableAcquisitionJobExecutor();
            $this->assertSame(120000, $executor->getAcquisitionMaxAgeInMillis());
        });
    }

    public function testInvalidMaxAgeEnvironmentFallsBackToDefault(): void
    {
        $this->withMaxAgeEnv('invalid', function (): void {
            $executor = new TestableAcquisitionJobExecutor();
            $this->assertSame(90000, $executor->getAcquisitionMaxAgeInMillis());
        });
    }

    public function testInactiveExecutorIsNotAlive(): void
    {
        $executor = new TestableAcquisitionJobExecutor();
        $executor->active = false;
        $executor->liveness()->markRunning(4321, AcquisitionLiveness::nowInMillis());

        $this->assertFalse($executor->isAcquisitionAlive());
        $this->assertSame(4321, $executor->getAcquisitionPid());
    }

    public function testExposesAcquisitionLivenessState(): void
    {
        $executor = new TestableAcquisitionJobExecutor();
        $now = AcquisitionLiveness::nowInMillis();
        $executor->liveness()->markRunning(4321, $now);

        $this->assertTrue($executor->isAcquisitionAlive());
        $this->assertSame(4321, $executor->getAcquisitionPid());
        $this->assertSame($now, $executor->getLastAcquisitionAt());
        $this->assertSame(0, $executor->getAcquisitionAgeInMillis($now));
    }

    public function testDeadProcessIsNotAlive(): void
    {
        $executor = new TestableAcquisitionJobExecutor();
        $executor->processAlive = false;
        $executor->liveness()->markRunning(4321, AcquisitionLiveness::nowInMillis());

        $this->assertFalse($executor->isAcquisitionAlive());
    }

    public function testRecordHeartbeatUpdatesLastAcquisitionAt(): void
    {
        $executor = new TestableAcquisitionJobExecutor();
        $executor->liveness()->markRunning(4321, 1000000);
        $executor->recordAcquisitionHeartbeat();

        $last = $executor->getLastAcquisitionAt();
        $this->assertNotNull($last);
        $this->assertGreaterThan(1000000, $last);
        $this->assertTrue($executor->isAcquisitionAlive());
    }

    public function testStoppedAcquisitionIsNotAlive(): void
    {
        $executor = new TestableAcquisitionJobExecutor();
        $executor->liveness()->markRunning(4321, AcquisitionLiveness::nowInMillis());
        $this->assertTrue($executor->isAcquisitionAlive());

        $executor->liveness()->markStopped();

        $this->assertFalse($executor->isAcquisitionAlive());
        $this->assertNull($executor->getAcquisitionPid());
    }

    public function testStaleAcquisitionIsNotAlive(): void
    {
        $executor = new TestableAcquisitionJobExecutor();
        $executor->setAcquisitionMaxAgeInMillis(1000);
        $now = AcquisitionLiveness::nowInMillis();
        $executor->liveness()->markRunning(4321, $now - 1001);

        $this->assertFalse($executor->isAcquisitionAlive());
    }

    public function testExposesExtendedAcquisitionDiagnostics(): void
    {
        $executor = new TestableAcquisitionJobExecutor();
        $executor->liveness()->markRunning(4321, 1000000);

        $executor->recordAcquisitionCycleStarted(1000100);
        $executor->recordAcquisitionPhase(AcquisitionLiveness::PHASE_ACQUIRE);
        $executor->recordAcquisitionPhase(AcquisitionLiveness::PHASE_EXECUTE);
        $executor->recordAcquisitionCycleFinished(1000200);
        $executor->recordAcquisitionError(1000300);

        $this->assertSame(AcquisitionLiveness::STATE_RUNNING, $executor->getAcquisitionState());
        $this->assertSame('running', $executor->getAcquisitionStateName());
        $this->assertSame(AcquisitionLiveness::PHASE_EXECUTE, $executor->getAcquisitionPhase());
        $this->assertSame('execute', $executor->getAcquisitionPhaseName());
        $this->assertSame(1000100, $executor->getAcquisitionLastCycleStartedAt());
        $this->assertSame(1000200, $executor->getAcquisitionLastCycleFinishedAt());
        $this->assertSame(1000300, $executor->getAcquisitionLastErrorAt());
        $this->assertTrue($executor->isAcquisitionProcessAlive());
    }

    public function testAcquisitionProcessAliveWrapperReportsDeadProcess(): void
    {
        $executor = new TestableAcquisitionJobExecutor();
        $executor->liveness()->markRunning(4321, 1000000);
        $this->assertTrue($executor->isAcquisitionProcessAlive());

        $executor->processAlive = false;
        $this->assertFalse($executor->isAcquisitionProcessAlive());
    }
}

class TestableAcquisitionJobExecutor extends JobExecutor
{
    public bool $active = true;
    public bool $processAlive = true;

    public function __construct()
    {
        parent::__construct();
    }

    public function liveness(): AcquisitionLiveness
    {
        return $this->acquisitionLiveness;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    protected function isProcessAlive(int $pid): bool
    {
        return $this->processAlive;
    }

    protected function startExecutingJobs(...$args): void
    {
    }

    protected function stopExecutingJobs(): void
    {
    }

    public function executeJobs(array $jobIds, ?ProcessEngineImpl $processEngine = null, ...$args): void
    {
    }
}
