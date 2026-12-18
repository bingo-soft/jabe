<?php

namespace Jabe\Impl\JobExecutor;

/**
 * Shared liveness state of the JobExecutor acquisition process.
 *
 * The state is kept in shared counters so that the acquisition child process
 * can update it while the parent process (health checks) reads it.
 */
class AcquisitionLiveness
{
    public const DEFAULT_MAX_AGE_IN_MILLIS = 90000;

    public const STATE_NOT_STARTED = 0;
    public const STATE_RUNNING = 1;
    public const STATE_STOPPED = 2;

    private $state;
    private $pid;
    private $heartbeatAt;
    private int $maxAgeInMillis;

    public function __construct(
        ?int $maxAgeInMillis = null,
        ?object $state = null,
        ?object $pid = null,
        ?object $heartbeatAt = null
    ) {
        $this->maxAgeInMillis = $maxAgeInMillis ?? self::DEFAULT_MAX_AGE_IN_MILLIS;
        if ($this->maxAgeInMillis <= 0) {
            throw new \InvalidArgumentException('Acquisition liveness max age must be positive');
        }

        $this->state = $state ?? self::createSharedCounter(self::STATE_NOT_STARTED);
        $this->pid = $pid ?? self::createSharedCounter(0);
        $this->heartbeatAt = $heartbeatAt ?? self::createSharedCounter(0);
    }

    private static function createSharedCounter(int $initialValue): object
    {
        if (class_exists(\Swoole\Atomic\Long::class)) {
            return new \Swoole\Atomic\Long($initialValue);
        }

        return new class($initialValue) {
            private int $value;

            public function __construct(int $value)
            {
                $this->value = $value;
            }

            public function get(): int
            {
                return $this->value;
            }

            public function set(int $value): void
            {
                $this->value = $value;
            }
        };
    }

    public function reset(): void
    {
        $this->state->set(self::STATE_NOT_STARTED);
        $this->pid->set(0);
        $this->heartbeatAt->set(0);
    }

    public function markProcessSpawned(int $pid): void
    {
        if ($this->getState() === self::STATE_STOPPED) {
            return;
        }
        if ($pid > 0) {
            $this->pid->set($pid);
        }
        $this->state->set(self::STATE_RUNNING);
    }

    public function markRunning(?int $pid = null, ?int $now = null): void
    {
        $this->state->set(self::STATE_RUNNING);
        $this->pid->set($pid ?? (int) getmypid());
        $this->heartbeatAt->set($now ?? self::nowInMillis());
    }

    public function markStopped(): void
    {
        $this->pid->set(0);
        $this->state->set(self::STATE_STOPPED);
    }

    public function recordHeartbeat(?int $now = null): void
    {
        if ($this->getState() !== self::STATE_RUNNING) {
            return;
        }
        $this->heartbeatAt->set($now ?? self::nowInMillis());
    }

    public function getState(): int
    {
        return (int) $this->state->get();
    }

    public function getPid(): ?int
    {
        $pid = (int) $this->pid->get();
        return $pid > 0 ? $pid : null;
    }

    public function getLastHeartbeatAt(): ?int
    {
        $heartbeatAt = (int) $this->heartbeatAt->get();
        return $heartbeatAt > 0 ? $heartbeatAt : null;
    }

    public function getAgeInMillis(?int $now = null): ?int
    {
        $heartbeatAt = $this->getLastHeartbeatAt();
        if ($heartbeatAt === null) {
            return null;
        }
        return max(0, ($now ?? self::nowInMillis()) - $heartbeatAt);
    }

    public function isAlive(?int $now = null): bool
    {
        if ($this->getState() !== self::STATE_RUNNING) {
            return false;
        }
        $age = $this->getAgeInMillis($now);
        return $age !== null && $age <= $this->maxAgeInMillis;
    }

    public function getMaxAgeInMillis(): int
    {
        return $this->maxAgeInMillis;
    }

    public function setMaxAgeInMillis(int $maxAgeInMillis): void
    {
        if ($maxAgeInMillis <= 0) {
            throw new \InvalidArgumentException('Acquisition liveness max age must be positive');
        }
        $this->maxAgeInMillis = $maxAgeInMillis;
    }

    public static function nowInMillis(): int
    {
        return (int) floor(microtime(true) * 1000);
    }
}
