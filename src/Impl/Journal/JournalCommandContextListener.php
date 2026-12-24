<?php

namespace Jabe\Impl\Journal;

use Jabe\Commons\Logging\MdcAccess;
use Jabe\Impl\Cfg\ProcessEngineConfigurationImpl;
use Jabe\Impl\Context\Context;
use Jabe\Impl\Interceptor\{
    CommandContext,
    CommandContextListenerInterface,
    CommandContextSuccessListenerInterface,
    CommandInterface
};

/**
 * Publishes command.started/completed/failed journal events.
 *
 * Top-level commands are completed only after the command context transaction
 * and sessions have closed successfully. Nested commands reusing a context
 * emit their own correlated start/finish events through emitFrame* methods.
 */
class JournalCommandContextListener implements CommandContextListenerInterface, CommandContextSuccessListenerInterface
{
    /**
     * @return array{id: string, name: string, started_at: float}
     */
    public static function emitStarted(
        CommandContext $commandContext,
        ?ProcessEngineConfigurationImpl $configuration,
        CommandInterface $command,
        bool $bindContext = true
    ): array {
        $frame = [
            'id' => JournalEventEmitter::nextCommandId($command),
            'name' => JournalEventEmitter::commandName($command),
            'started_at' => microtime(true),
        ];
        try {
            $configuration = $configuration ?? $commandContext->getProcessEngineConfiguration();
            if (!JournalEventEmitter::isEnabled($configuration)) {
                return $frame;
            }
            if ($bindContext && method_exists($commandContext, 'setJournalCommandId')) {
                try {
                    $commandContext->setJournalCommandId($frame['id']);
                    $commandContext->setJournalCommandName($frame['name']);
                    $commandContext->setJournalCommandStartedAt($frame['started_at']);
                    if (method_exists($commandContext, 'resetJournalCommandCompletion')) {
                        $commandContext->resetJournalCommandCompletion();
                    }
                } catch (\Throwable $ignored) {
                }
            }
            $payload = self::framePayload($commandContext, $frame);
            $payload['status'] = 'running';
            $payload['timestamp'] = JournalEventSanitizer::nowUtc();
            JournalEventEmitter::emit($configuration, 'command.started', $payload);
        } catch (\Throwable $ignored) {
        }
        return $frame;
    }

    public static function emitFrameCompleted(CommandContext $commandContext, array $frame): void
    {
        try {
            $configuration = $commandContext->getProcessEngineConfiguration();
            if (!JournalEventEmitter::isEnabled($configuration) || !self::isValidFrame($frame)) {
                return;
            }
            $payload = self::framePayload($commandContext, $frame);
            $payload['status'] = 'success';
            $payload['duration_ms'] = JournalEventSanitizer::durationMs((float) $frame['started_at']);
            $payload['timestamp'] = JournalEventSanitizer::nowUtc();
            JournalEventEmitter::emit($configuration, 'command.completed', $payload);
        } catch (\Throwable $ignored) {
        }
    }

    public static function emitFrameFailed(CommandContext $commandContext, array $frame, \Throwable $throwable): void
    {
        self::emitFailed($commandContext, $frame, $throwable, false);
    }

    public function onCommandContextClose(CommandContext $commandContext): void
    {
        // Completion is emitted only after commit/session close succeeded.
    }

    public function onCommandContextSucceeded(CommandContext $commandContext): void
    {
        $this->emitCompleted($commandContext);
    }

    private function emitCompleted(CommandContext $commandContext): void
    {
        try {
            $configuration = $commandContext->getProcessEngineConfiguration();
            if (!JournalEventEmitter::isEnabled($configuration)) {
                return;
            }
            if (method_exists($commandContext, 'isJournalCommandCompletionEmitted')
                && $commandContext->isJournalCommandCompletionEmitted()
            ) {
                return;
            }
            $frame = self::contextFrame($commandContext);
            if (!self::isValidFrame($frame)) {
                return;
            }
            $payload = self::framePayload($commandContext, $frame);
            $payload['status'] = 'success';
            $payload['duration_ms'] = JournalEventSanitizer::durationMs((float) $frame['started_at']);
            $payload['timestamp'] = JournalEventSanitizer::nowUtc();
            JournalEventEmitter::emit($configuration, 'command.completed', $payload);
            if (method_exists($commandContext, 'markJournalCommandCompletionEmitted')) {
                $commandContext->markJournalCommandCompletionEmitted();
            }
        } catch (\Throwable $ignored) {
        }
    }

    public function onCommandFailed(CommandContext $commandContext, \Throwable $t): void
    {
        self::emitFailed($commandContext, self::contextFrame($commandContext), $t, true);
    }

    private static function emitFailed(
        CommandContext $commandContext,
        array $frame,
        \Throwable $throwable,
        bool $markContext
    ): void {
        try {
            $configuration = $commandContext->getProcessEngineConfiguration();
            if (!JournalEventEmitter::isEnabled($configuration) || !self::isValidFrame($frame)) {
                return;
            }
            $payload = self::framePayload($commandContext, $frame);
            $payload['status'] = 'failure';
            $payload['duration_ms'] = JournalEventSanitizer::durationMs((float) $frame['started_at']);
            $payload['timestamp'] = JournalEventSanitizer::nowUtc();
            $trace = null;
            $invocation = Context::getCommandInvocationContext();
            if ($invocation !== null) {
                $bpmnStackTrace = $invocation->getBpmnStackTrace();
                if ($bpmnStackTrace !== null) {
                    $trace = $bpmnStackTrace->getLastStackTrace();
                }
            }
            $payload['error'] = JournalEventEmitter::errorPayload($throwable, $trace);
            JournalEventEmitter::emit($configuration, 'command.failed', $payload);
            if ($markContext && method_exists($commandContext, 'markJournalCommandCompletionEmitted')) {
                $commandContext->markJournalCommandCompletionEmitted();
            }
        } catch (\Throwable $ignored) {
        }
    }

    private static function contextFrame(CommandContext $commandContext): array
    {
        $id = method_exists($commandContext, 'getJournalCommandId') ? $commandContext->getJournalCommandId() : null;
        $name = method_exists($commandContext, 'getJournalCommandName') ? $commandContext->getJournalCommandName() : null;
        $startedAt = method_exists($commandContext, 'getJournalCommandStartedAt') ? $commandContext->getJournalCommandStartedAt() : null;
        return [
            'id' => $id,
            'name' => $name,
            'started_at' => $startedAt,
        ];
    }

    private static function isValidFrame(array $frame): bool
    {
        return isset($frame['id']) && is_string($frame['id']) && $frame['id'] !== '';
    }

    private static function framePayload(CommandContext $commandContext, array $frame): array
    {
        $payload = [
            'command_id' => (string) $frame['id'],
            'details' => [
                'command' => isset($frame['name']) && is_string($frame['name']) && $frame['name'] !== ''
                    ? $frame['name']
                    : 'unknown_command',
            ],
        ];
        try {
            $mdc = MdcAccess::all();
            $map = [
                'processInstanceId' => 'process_instance_id',
                'processDefinitionId' => 'process_definition_id',
                'processDefinitionKey' => 'process_definition_key',
                'businessKey' => 'business_key',
                'activityId' => 'activity_id',
                'activityName' => 'activity_name',
            ];
            foreach ($map as $mdcKey => $payloadKey) {
                if (isset($mdc[$mdcKey]) && $mdc[$mdcKey] !== null && $mdc[$mdcKey] !== '') {
                    $payload[$payloadKey] = $mdc[$mdcKey];
                }
            }
        } catch (\Throwable $ignored) {
        }
        if (isset($payload['process_instance_id'])) {
            $payload['root_process_instance_id'] = $payload['process_instance_id'];
            $payload['trace_id'] = $payload['process_instance_id'];
        }
        return $payload;
    }
}
