<?php

namespace Tests\Impl\JobExecutor;

use Jabe\Impl\JobExecutor\BackoffJobAcquisitionStrategy;
use PHPUnit\Framework\TestCase;

class BackoffJobAcquisitionStrategyTest extends TestCase
{
    public function testBackoffJitterIsBoundedAndNeverExceedsMaxBackoff(): void
    {
        $strategy = new TestableBackoffJobAcquisitionStrategy();
        $strategy->setBackoffStateForTest(2, true);

        for ($i = 0; $i < 50; $i++) {
            $waitTime = $strategy->getWaitTime();

            $this->assertGreaterThanOrEqual(0, $waitTime);
            $this->assertLessThanOrEqual(300, $waitTime);
        }
    }

    public function testIdleWaitTimeStaysWithinConfiguredMaximum(): void
    {
        $strategy = new TestableBackoffJobAcquisitionStrategy();
        $strategy->setIdleStateForTest(10);

        for ($i = 0; $i < 50; $i++) {
            $waitTime = $strategy->getWaitTime();

            $this->assertGreaterThanOrEqual(0, $waitTime);
            $this->assertLessThanOrEqual(30000, $waitTime);
        }
    }
}

class TestableBackoffJobAcquisitionStrategy extends BackoffJobAcquisitionStrategy
{
    public function __construct()
    {
        parent::__construct(5000, 2.0, 30000, 100, 2.0, 1000, 100, 3);
    }

    public function setBackoffStateForTest(int $level, bool $applyJitter): void
    {
        $this->backoffLevel = $level;
        $this->applyJitter = $applyJitter;
    }

    public function setIdleStateForTest(int $level): void
    {
        $this->idleLevel = $level;
    }
}
