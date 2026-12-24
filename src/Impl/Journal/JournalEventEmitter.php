<?php

namespace Jabe\Impl\Journal;

use Jabe\Commons\Logging\MdcAccess;
use Jabe\Impl\Cfg\ProcessEngineConfigurationImpl;
use Jabe\Impl\Context\Context;
use Jabe\Impl\Interceptor\CommandInvocationContext;
use Jabe\Impl\Persistence\Entity\JobEntity;

/**
 * Thin, failure-safe bridge from Jabe runtime hooks to the configured sink.
 */
final class JournalEventEmitter
{
    private static int $commandSequence = 0;

    public static function emit(?ProcessEngineConfigurationImpl $configuration, string $event, array $payload = []): void
    {
        try {
            if ($configuration === null) {
                return;
            }
            $sink = $configuration->getJournalEventSink();
            if ($sink === null) {
                return;
            }
            $sanitized = JournalEventSanitizer::sanitize($event, $payload);
            $sink->emit($event, $sanitized);
        } catch (\Throwable $ignored) {
        }
    }

    public static function emitWithContext(string $event, array $payload = []): void
    {
        try {
            self::emit(Context::getProcessEngineConfiguration(), $event, $payload);
        } catch (\Throwable $ignored) {
        }
    }

    public static function isEnabled(?ProcessEngineConfigurationImpl $configuration): bool
    {
        try {
            return $configuration !== null && $configuration->getJournalEventSink() !== null;
        } catch (\Throwable $ignored) {
            return false;
        }
    }

    public static function executionPayload($execution, array $extra = []): array
    {
        $payload = $extra;
        if (!is_object($execution)) {
            return $payload;
        }
        $payload = array_merge(self::executionContext($execution), $payload);
        if (!isset($payload['activity_id'])) {
            $payload['activity_id'] = self::safeCall($execution, 'getCurrentActivityId')
                ?? self::safeCall($execution, 'getActivityId');
        }
        if (!isset($payload['activity_name'])) {
            $payload['activity_name'] = self::safeCall($execution, 'getCurrentActivityName');
        }
        if (!isset($payload['execution_id'])) {
            $payload['execution_id'] = self::safeCall($execution, 'getId');
        }
        $activity = self::safeCall($execution, 'getActivity');
        if (is_object($activity)) {
            if (!isset($payload['activity_id'])) {
                $payload['activity_id'] = self::safeCall($activity, 'getId');
            }
            if (!isset($payload['activity_name'])) {
                $payload['activity_name'] = self::safeCall($activity, 'getName');
            }
            if (!isset($payload['activity_type'])) {
                $payload['activity_type'] = self::safeCall($activity, 'getProperty', ['type']);
            }
        }
        $processDefinition = self::safeCall($execution, 'getProcessDefinition');
        if (is_object($processDefinition)) {
            if (!isset($payload['process_definition_id'])) {
                $payload['process_definition_id'] = self::safeCall($processDefinition, 'getId');
            }
            if (!isset($payload['process_definition_key'])) {
                $payload['process_definition_key'] = self::safeCall($processDefinition, 'getKey');
            }
            if (!isset($payload['process_definition_name'])) {
                $payload['process_definition_name'] = self::safeCall($processDefinition, 'getName');
            }
        }
        return $payload;
    }

    public static function executionContext($execution): array
    {
        $payload = [];
        if (!is_object($execution)) {
            return $payload;
        }
        $processInstanceId = self::safeCall($execution, 'getProcessInstanceId');
        if ($processInstanceId === null) {
            $processInstance = self::safeCall($execution, 'getProcessInstance');
            if (is_object($processInstance)) {
                $processInstanceId = self::safeCall($processInstance, 'getId');
            }
        }
        if ($processInstanceId !== null) {
            $payload['process_instance_id'] = (string) $processInstanceId;
            $payload['root_process_instance_id'] = (string) $processInstanceId;
            $payload['trace_id'] = (string) $processInstanceId;
        }
        $businessKey = self::safeCall($execution, 'getBusinessKey');
        if ($businessKey !== null) {
            $payload['business_key'] = (string) $businessKey;
        }
        $processDefinitionId = self::safeCall($execution, 'getProcessDefinitionId');
        if ($processDefinitionId !== null) {
            $payload['process_definition_id'] = (string) $processDefinitionId;
        }
        $processDefinition = self::safeCall($execution, 'getProcessDefinition');
        if (is_object($processDefinition)) {
            $payload['process_definition_id'] = $payload['process_definition_id']
                ?? self::nullToString(self::safeCall($processDefinition, 'getId'));
            $key = self::safeCall($processDefinition, 'getKey');
            if ($key !== null) {
                $payload['process_definition_key'] = (string) $key;
            }
            $name = self::safeCall($processDefinition, 'getName');
            if ($name !== null) {
                $payload['process_definition_name'] = (string) $name;
            }
        }
        $executionId = self::safeCall($execution, 'getId');
        if ($executionId !== null) {
            $payload['execution_id'] = (string) $executionId;
        }
        return $payload;
    }

    public static function jobPayload(?JobEntity $job, array $extra = []): array
    {
        $payload = $extra;
        if ($job === null) {
            return $payload;
        }
        $map = [
            'job_id' => 'getId',
            'process_instance_id' => 'getProcessInstanceId',
            'process_definition_id' => 'getProcessDefinitionId',
            'process_definition_key' => 'getProcessDefinitionKey',
            'activity_id' => 'getActivityId',
        ];
        foreach ($map as $field => $method) {
            $value = self::safeCall($job, $method);
            if ($value !== null) {
                $payload[$field] = (string) $value;
            }
        }
        $details = isset($payload['details']) && is_array($payload['details']) ? $payload['details'] : [];
        $jobType = self::safeCall($job, 'getJobHandlerType');
        if ($jobType === null) {
            $jobType = self::safeCall($job, 'getType');
        }
        if ($jobType !== null) {
            $details['job_type'] = (string) $jobType;
        }
        $retries = self::safeCall($job, 'getRetries');
        if ($retries !== null) {
            $details['retries'] = (int) $retries;
        }
        $dueDate = self::safeCall($job, 'getDuedate');
        if ($dueDate !== null) {
            $details['due_date'] = (string) $dueDate;
        }
        $failedActivityId = self::safeCall($job, 'getFailedActivityId');
        if ($failedActivityId !== null) {
            $details['failed_activity_id'] = (string) $failedActivityId;
        }
        if ($details !== []) {
            $payload['details'] = $details;
        }
        $processInstanceId = $payload['process_instance_id'] ?? null;
        if ($processInstanceId !== null) {
            $payload['root_process_instance_id'] = $payload['root_process_instance_id'] ?? $processInstanceId;
            $payload['trace_id'] = $payload['trace_id'] ?? $processInstanceId;
        }
        return $payload;
    }

    public static function errorPayload(?\Throwable $throwable, ?string $extraStack = null, array $extra = []): ?array
    {
        if ($throwable === null) {
            return null;
        }
        $stack = self::composeStack($throwable, $extraStack);
        return array_merge([
            'class' => get_class($throwable),
            'message' => $throwable->getMessage(),
            'code' => $throwable->getCode(),
            'cause_chain' => self::causeChain($throwable),
            'stack' => $stack,
            'retryable' => $throwable instanceof \Jabe\ProcessEngineException ? false : null,
            'service' => 'jabe',
        ], $extra);
    }

    public static function composeStack(\Throwable $throwable, ?string $bpmnTrace = null): ?string
    {
        $parts = [];
        if ($bpmnTrace !== null && trim($bpmnTrace) !== '') {
            $parts[] = trim($bpmnTrace);
        }
        $throwableTrace = $throwable->getTraceAsString();
        if ($trace = trim($throwableTrace)) {
            $parts[] = $trace;
        }
        if ($parts === []) {
            return null;
        }
        $lines = preg_split('/\r\n|\r|\n/', implode("\n", $parts)) ?: [];
        return implode("\n", array_slice($lines, 0, JournalEventSanitizer::MAX_STACK_LINES));
    }

    public static function causeChain(\Throwable $throwable): ?array
    {
        $previous = $throwable->getPrevious();
        if ($previous === null) {
            return null;
        }
        $chain = [];
        $current = $previous;
        $guard = 0;
        while ($current !== null && $guard++ < 10) {
            $chain[] = [
                'class' => get_class($current),
                'message' => $current->getMessage(),
                'code' => $current->getCode(),
            ];
            $current = $current->getPrevious();
        }
        return $chain;
    }

    public static function nextCommandId($command): string
    {
        self::$commandSequence++;
        $short = is_object($command)
            ? (new \ReflectionClass($command))->getShortName()
            : (is_string($command) ? $command : 'Command');
        return sprintf('jabe-%d-%d-%s', getmypid(), self::$commandSequence, $short);
    }

    public static function commandName($command): string
    {
        if (is_object($command)) {
            try {
                $ref = new \ReflectionClass($command);
                return $ref->isAnonymous() ? 'anonymous_command' : $ref->getShortName();
            } catch (\Throwable $ignored) {
            }
        } elseif (is_string($command)) {
            return $command;
        }
        return 'unknown_command';
    }

    public static function currentCommandInvocation(): ?CommandInvocationContext
    {
        try {
            $context = Context::getCommandInvocationContext();
            return $context instanceof CommandInvocationContext ? $context : null;
        } catch (\Throwable $ignored) {
            return null;
        }
    }

    public static function debugCommand(string $phase, $command, array $context = []): void
    {
        try {
            $level = strtoupper(trim((string) getenv('LOG_LEVEL')));
            if (!in_array($level, ['DEBUG', 'TRACE', 'ALL'], true)) {
                return;
            }
            $mdc = MdcAccess::all();
            $allowedMdc = [];
            foreach (['processInstanceId', 'processDefinitionId', 'processDefinitionKey', 'activityId', 'activityName', 'businessKey', 'tenantId', 'jobId', 'engineName'] as $key) {
                if (isset($mdc[$key]) && $mdc[$key] !== null && $mdc[$key] !== '') {
                    $allowedMdc[$key] = (string) $mdc[$key];
                }
            }
            $line = sprintf(
                'level=DEBUG service=jabe event=command.%s command=%s mdc=%s',
                $phase,
                self::commandName($command),
                json_encode($allowedMdc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );
            @fwrite(STDERR, JournalEventSanitizer::redact($line) . PHP_EOL);
        } catch (\Throwable $ignored) {
        }
    }

    public static function safeCall($object, string $method, array $args = [])
    {
        try {
            if (is_object($object) && is_callable([$object, $method])) {
                return $object->{$method}(...$args);
            }
        } catch (\Throwable $ignored) {
        }
        return null;
    }

    private static function nullToString($value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
