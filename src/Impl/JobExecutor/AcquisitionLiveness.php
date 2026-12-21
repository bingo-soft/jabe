<?php

namespace Jabe\Impl\JobExecutor;

/**
 * Shared liveness and diagnostics state of the JobExecutor acquisition process.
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

    public const PHASE_IDLE = 0;
    public const PHASE_ACQUIRE = 1;
    public const PHASE_EXECUTE = 2;
    public const PHASE_WAIT = 3;
    public const PHASE_STOPPED = 4;

    private const STATE_NAMES = [
        self::STATE_NOT_STARTED => 'not_started',
        self::STATE_RUNNING => 'running',
        self::STATE_STOPPED => 'stopped',
    ];

    private const PHASE_NAMES = [
        self::PHASE_IDLE => 'idle',
        self::PHASE_ACQUIRE => 'acquire',
        self::PHASE_EXECUTE => 'execute',
        self::PHASE_WAIT => 'wait',
        self::PHASE_STOPPED => 'stopped',
    ];

    private $state;
    private $pid;
    private $heartbeatAt;
    private $phase;
    private $lastCycleStartedAt;
    private $lastCycleFinishedAt;
    private $lastErrorAt;
    private int $maxAgeInMillis;

    public function __construct(
        ?int $maxAgeInMillis = null,
        ?object $state = null,
        ?object $pid = null,
        ?object $heartbeatAt = null,
        ?object $phase = null,
        ?object $lastCycleStartedAt = null,
        ?object $lastCycleFinishedAt = null,
        ?object $lastErrorAt = null
    ) {
        $this->maxAgeInMillis = $maxAgeInMillis ?? self::DEFAULT_MAX_AGE_IN_MILLIS;
        if ($this->maxAgeInMillis <= 0) {
            throw new \InvalidArgumentException('Acquisition liveness max age must be positive');
        }

        $this->state = $state ?? self::createSharedCounter(self::STATE_NOT_STARTED);
        $this->pid = $pid ?? self::createSharedCounter(0);
        $this->heartbeatAt = $heartbeatAt ?? self::createSharedCounter(0);
        $this->phase = $phase ?? self::createSharedCounter(self::PHASE_IDLE);
        $this->lastCycleStartedAt = $lastCycleStartedAt ?? self::createSharedCounter(0);
        $this->lastCycleFinishedAt = $lastCycleFinishedAt ?? self::createSharedCounter(0);
        $this->lastErrorAt = $lastErrorAt ?? self::createSharedCounter(0);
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
        $this->phase->set(self::PHASE_IDLE);
        $this->lastCycleStartedAt->set(0);
        $this->lastCycleFinishedAt->set(0);
        $this->lastErrorAt->set(0);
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
        $this->phase->set(self::PHASE_IDLE);
        $this->lastCycleStartedAt->set(0);
        $this->lastCycleFinishedAt->set(0);
        $this->lastErrorAt->set(0);
    }

    public function markStopped(): void
    {
        $this->pid->set(0);
        $this->state->set(self::STATE_STOPPED);
        $this->phase->set(self::PHASE_STOPPED);
    }

    public function recordHeartbeat(?int $now = null): void
    {
        if ($this->getState() !== self::STATE_RUNNING) {
            return;
        }
        $this->heartbeatAt->set($now ?? self::nowInMillis());
    }

    public function recordPhase(int $phase): void
    {
        if ($this->getState() !== self::STATE_RUNNING) {
            return;
        }
        if (!array_key_exists($phase, self::PHASE_NAMES)) {
            return;
        }
        $this->phase->set($phase);
    }

    public function recordCycleStarted(?int $now = null): void
    {
        if ($this->getState() !== self::STATE_RUNNING) {
            return;
        }
        $this->lastCycleStartedAt->set($now ?? self::nowInMillis());
    }

    public function recordCycleFinished(?int $now = null): void
    {
        if ($this->getState() !== self::STATE_RUNNING) {
            return;
        }
        $this->lastCycleFinishedAt->set($now ?? self::nowInMillis());
    }

    public function recordError(?int $now = null): void
    {
        if ($this->getState() !== self::STATE_RUNNING) {
            return;
        }
        $this->lastErrorAt->set($now ?? self::nowInMillis());
    }

    public function getState(): int
    {
        return (int) $this->state->get();
    }

    public function getStateName(?int $state = null): string
    {
        $resolved = $state ?? $this->getState();
        return self::STATE_NAMES[$resolved] ?? 'unknown';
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

    public function getPhase(): int
    {
        return (int) $this->phase->get();
    }

    public function getPhaseName(?int $phase = null): string
    {
        $resolved = $phase ?? $this->getPhase();
        return self::PHASE_NAMES[$resolved] ?? 'unknown';
    }

    public function getLastCycleStartedAt(): ?int
    {
        $startedAt = (int) $this->lastCycleStartedAt->get();
        return $startedAt > 0 ? $startedAt : null;
    }

    public function getLastCycleFinishedAt(): ?int
    {
        $finishedAt = (int) $this->lastCycleFinishedAt->get();
        return $finishedAt > 0 ? $finishedAt : null;
    }

    public function getLastErrorAt(): ?int
    {
        $errorAt = (int) $this->lastErrorAt->get();
        return $errorAt > 0 ? $errorAt : null;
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
