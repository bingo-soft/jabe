<?php

namespace Tests\Impl\JobExecutor;

use Jabe\Impl\JobExecutor\AcquisitionLiveness;
use PHPUnit\Framework\TestCase;

class AcquisitionLivenessTest extends TestCase
{
    public function testInitialStateIsInactive(): void
    {
        $liveness = new AcquisitionLiveness();

        $this->assertSame(AcquisitionLiveness::STATE_NOT_STARTED, $liveness->getState());
        $this->assertFalse($liveness->isAlive());
        $this->assertNull($liveness->getPid());
        $this->assertNull($liveness->getLastHeartbeatAt());
        $this->assertNull($liveness->getAgeInMillis());
    }

    public function testSpawnedProcessWithoutHeartbeatIsNotAlive(): void
    {
        $liveness = new AcquisitionLiveness();
        $liveness->markProcessSpawned(4321);

        $this->assertSame(AcquisitionLiveness::STATE_RUNNING, $liveness->getState());
        $this->assertSame(4321, $liveness->getPid());
        $this->assertNull($liveness->getLastHeartbeatAt());
        $this->assertFalse($liveness->isAlive());
    }

    public function testRunningProcessIsAliveAndExposesMetadata(): void
    {
        $liveness = new AcquisitionLiveness();
        $liveness->markRunning(4321, 1000000);

        $this->assertTrue($liveness->isAlive(1000000));
        $this->assertTrue($liveness->isAlive(1000000 + AcquisitionLiveness::DEFAULT_MAX_AGE_IN_MILLIS));
        $this->assertFalse($liveness->isAlive(1000000 + AcquisitionLiveness::DEFAULT_MAX_AGE_IN_MILLIS + 1));
        $this->assertSame(4321, $liveness->getPid());
        $this->assertSame(1000000, $liveness->getLastHeartbeatAt());
        $this->assertSame(500, $liveness->getAgeInMillis(1000500));
    }

    public function testHeartbeatRefreshKeepsProcessAlive(): void
    {
        $liveness = new AcquisitionLiveness(1000);
        $liveness->markRunning(4321, 1000000);

        $this->assertFalse($liveness->isAlive(1001001));
        $liveness->recordHeartbeat(1001001);

        $this->assertTrue($liveness->isAlive(1001001));
        $this->assertTrue($liveness->isAlive(1002001));
        $this->assertFalse($liveness->isAlive(1002002));
    }

    public function testHeartbeatIsIgnoredBeforeProcessIsRunning(): void
    {
        $liveness = new AcquisitionLiveness();
        $liveness->recordHeartbeat(1000000);

        $this->assertNull($liveness->getLastHeartbeatAt());
        $this->assertFalse($liveness->isAlive(1000000));
    }

    public function testStoppedProcessIsNotAlive(): void
    {
        $liveness = new AcquisitionLiveness();
        $liveness->markRunning(4321, 1000000);
        $this->assertTrue($liveness->isAlive(1000000));

        $liveness->markStopped();

        $this->assertSame(AcquisitionLiveness::STATE_STOPPED, $liveness->getState());
        $this->assertNull($liveness->getPid());
        $this->assertFalse($liveness->isAlive(1000000));
    }

    public function testResetClearsPreviousState(): void
    {
        $liveness = new AcquisitionLiveness();
        $liveness->markRunning(4321, 1000000);
        $liveness->reset();

        $this->assertSame(AcquisitionLiveness::STATE_NOT_STARTED, $liveness->getState());
        $this->assertNull($liveness->getPid());
        $this->assertNull($liveness->getLastHeartbeatAt());
        $this->assertFalse($liveness->isAlive(1000000));
    }

    public function testMaxAgeCanBeUpdatedAndMustBePositive(): void
    {
        $liveness = new AcquisitionLiveness(1000);
        $this->assertSame(1000, $liveness->getMaxAgeInMillis());

        $liveness->setMaxAgeInMillis(5000);
        $this->assertSame(5000, $liveness->getMaxAgeInMillis());

        $this->expectException(\InvalidArgumentException::class);
        $liveness->setMaxAgeInMillis(0);
    }

    public function testConstructorRejectsNonPositiveMaxAge(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AcquisitionLiveness(-1);
    }

    public function testPhaseAndCycleDiagnosticsAreTracked(): void
    {
        $liveness = new AcquisitionLiveness();
        $liveness->markRunning(4321, 1000000);

        $this->assertSame(AcquisitionLiveness::PHASE_IDLE, $liveness->getPhase());
        $this->assertSame('idle', $liveness->getPhaseName());
        $this->assertSame('running', $liveness->getStateName());

        $liveness->recordCycleStarted(1000100);
        $liveness->recordPhase(AcquisitionLiveness::PHASE_ACQUIRE);
        $liveness->recordCycleFinished(1000300);
        $liveness->recordError(1000400);

        $this->assertSame(AcquisitionLiveness::PHASE_ACQUIRE, $liveness->getPhase());
        $this->assertSame('acquire', $liveness->getPhaseName());
        $this->assertSame(1000100, $liveness->getLastCycleStartedAt());
        $this->assertSame(1000300, $liveness->getLastCycleFinishedAt());
        $this->assertSame(1000400, $liveness->getLastErrorAt());
        $this->assertTrue($liveness->isAlive(1000400));
    }

    public function testStoppedStateAndPhaseAreReported(): void
    {
        $liveness = new AcquisitionLiveness();
        $liveness->markRunning(4321, 1000000);
        $liveness->recordPhase(AcquisitionLiveness::PHASE_WAIT);

        $liveness->markStopped();

        $this->assertSame(AcquisitionLiveness::STATE_STOPPED, $liveness->getState());
        $this->assertSame('stopped', $liveness->getStateName());
        $this->assertSame(AcquisitionLiveness::PHASE_STOPPED, $liveness->getPhase());
        $this->assertSame('stopped', $liveness->getPhaseName());
    }

    public function testDiagnosticUpdatesAreIgnoredWhenNotRunning(): void
    {
        $liveness = new AcquisitionLiveness();
        $liveness->recordPhase(AcquisitionLiveness::PHASE_ACQUIRE);
        $liveness->recordCycleStarted(1000);
        $liveness->recordCycleFinished(1000);
        $liveness->recordError(1000);

        $this->assertSame(AcquisitionLiveness::PHASE_IDLE, $liveness->getPhase());
        $this->assertNull($liveness->getLastCycleStartedAt());
        $this->assertNull($liveness->getLastCycleFinishedAt());
        $this->assertNull($liveness->getLastErrorAt());

        $liveness->markRunning(4321, 2000);
        $liveness->markStopped();
        $liveness->recordCycleStarted(3000);
        $liveness->recordError(3000);

        $this->assertNull($liveness->getLastCycleStartedAt());
        $this->assertNull($liveness->getLastErrorAt());
    }

    public function testResetClearsDiagnosticState(): void
    {
        $liveness = new AcquisitionLiveness();
        $liveness->markRunning(4321, 1000);
        $liveness->recordCycleStarted(1100);
        $liveness->recordCycleFinished(1200);
        $liveness->recordError(1300);
        $liveness->recordPhase(AcquisitionLiveness::PHASE_EXECUTE);

        $liveness->reset();

        $this->assertSame(AcquisitionLiveness::PHASE_IDLE, $liveness->getPhase());
        $this->assertNull($liveness->getLastCycleStartedAt());
        $this->assertNull($liveness->getLastCycleFinishedAt());
        $this->assertNull($liveness->getLastErrorAt());
    }
}
