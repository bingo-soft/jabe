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
}
