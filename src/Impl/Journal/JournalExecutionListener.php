<?php

namespace Jabe\Impl\Journal;

use Jabe\Delegate\ExecutionListenerInterface;
use Jabe\Impl\Cfg\ProcessEngineConfigurationImpl;
use Jabe\Impl\Context\Context;

/**
 * Built-in execution listener that publishes process/activity lifecycle events.
 */
final class JournalExecutionListener implements ExecutionListenerInterface
{
    private $configuration;
    private string $scopeType;
    /** @var \WeakMap<object, float> */
    private \WeakMap $startedAt;

    public function __construct(?ProcessEngineConfigurationImpl $configuration, string $scopeType)
    {
        $this->configuration = $configuration;
        $this->scopeType = $scopeType === 'process' ? 'process' : 'activity';
        $this->startedAt = new \WeakMap();
    }

    public function notify($execution): void
    {
        try {
            $configuration = $this->configuration;
            if ($configuration === null) {
                $configuration = Context::getProcessEngineConfiguration();
            }
            if (!JournalEventEmitter::isEnabled($configuration)) {
                return;
            }

            $phase = JournalEventEmitter::safeCall($execution, 'getEventName');
            $now = microtime(true);
            $base = JournalEventEmitter::executionPayload($execution);

            if ($this->scopeType === 'process') {
                if ($phase === ExecutionListenerInterface::EVENTNAME_START) {
                    $this->rememberStart($execution, $now);
                    $base['status'] = 'running';
                    JournalEventEmitter::emit($configuration, 'process.started', $base);
                    return;
                }
                if ($phase === ExecutionListenerInterface::EVENTNAME_END) {
                    $canceled = (bool) JournalEventEmitter::safeCall($execution, 'isCanceled');
                    $started = $this->consumeStart($execution);
                    $base['duration_ms'] = JournalEventSanitizer::durationMs($started);
                    if ($canceled) {
                        $base['status'] = 'canceled';
                        JournalEventEmitter::emit($configuration, 'process.terminated', $base);
                    } else {
                        $base['status'] = 'success';
                        JournalEventEmitter::emit($configuration, 'process.completed', $base);
                    }
                }
                return;
            }

            if ($phase === ExecutionListenerInterface::EVENTNAME_START) {
                $this->rememberStart($execution, $now);
                $base['status'] = 'running';
                JournalEventEmitter::emit($configuration, 'activity.started', $base);
                return;
            }
            if ($phase === ExecutionListenerInterface::EVENTNAME_END) {
                $canceled = (bool) JournalEventEmitter::safeCall($execution, 'isCanceled');
                $started = $this->consumeStart($execution);
                $base['duration_ms'] = JournalEventSanitizer::durationMs($started);
                if ($canceled) {
                    $base['status'] = 'canceled';
                    JournalEventEmitter::emit($configuration, 'activity.canceled', $base);
                } else {
                    $base['status'] = 'success';
                    JournalEventEmitter::emit($configuration, 'activity.completed', $base);
                }
            }
        } catch (\Throwable $ignored) {
        }
    }

    private function rememberStart($execution, float $now): void
    {
        try {
            if (is_object($execution)) {
                $this->startedAt[$execution] = $now;
            }
        } catch (\Throwable $ignored) {
        }
    }

    private function consumeStart($execution): ?float
    {
        try {
            if (is_object($execution) && isset($this->startedAt[$execution])) {
                $started = $this->startedAt[$execution];
                unset($this->startedAt[$execution]);
                return is_float($started) ? $started : null;
            }
        } catch (\Throwable $ignored) {
        }
        return null;
    }
}
