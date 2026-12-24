<?php

namespace Tests\Impl\Journal;

use Jabe\Commons\Logging\MdcAccess;
use Jabe\Impl\Bpmn\Parser\JournalBpmnParseListener;
use Jabe\Impl\Cfg\ProcessEngineConfigurationImpl;
use Jabe\Impl\Context\Context;
use Jabe\Impl\Interceptor\{
    CommandContext,
    CommandInterface,
    CommandContextSuccessListenerInterface
};
use Jabe\Impl\JobExecutor\{
    ExecuteJobHelper,
    FailedJobListener,
    JobFailureCollector,
    SuccessfulJobListener
};
use Jabe\Impl\Journal\{
    JournalCommandContextListener,
    JournalEventEmitter,
    JournalEventSinkInterface,
    JournalEventSanitizer,
    JournalExecutionListener
};
use Jabe\Impl\Persistence\Entity\{
    ExecutionEntity,
    JobManager,
    ProcessDefinitionEntity,
    TimerEntity
};
use Jabe\Impl\Pvm\Process\ActivityImpl;
use Jabe\Impl\Pvm\Runtime\Operation\BasePvmAtomicOperationTrait;
use Jabe\Impl\Pvm\PvmEvent;
use PHPUnit\Framework\TestCase;
use Sax\Element;

class JournalTestConfiguration extends ProcessEngineConfigurationImpl
{
    public function __construct()
    {
        // Skip the Swoole-backed parent constructor for pure unit tests.
    }

    protected function getDefaultCommandInterceptorsTxRequired(): array
    {
        return [];
    }

    protected function getDefaultCommandInterceptorsTxRequiresNew(): array
    {
        return [];
    }

    public function isMetricsEnabled(): bool
    {
        return false;
    }
}

class CapturingJournalSink implements JournalEventSinkInterface
{
    public array $events = [];

    public function emit(string $event, array $payload): void
    {
        $this->events[] = ['event' => $event, 'payload' => $payload];
    }
}

class ThrowingJournalSink implements JournalEventSinkInterface
{
    public function emit(string $event, array $payload): void
    {
        throw new \RuntimeException('sink down');
    }
}

class JournalTestCommandContext extends CommandContext
{
    private $testConfiguration;

    public function __construct(ProcessEngineConfigurationImpl $configuration)
    {
        $this->testConfiguration = $configuration;
    }

    public function getProcessEngineConfiguration(): ProcessEngineConfigurationImpl
    {
        return $this->testConfiguration;
    }
}

class JournalNoopCommand implements CommandInterface
{
    private string $name;

    public function __construct(string $name = 'noop')
    {
        $this->name = $name;
    }

    public function execute(CommandContext $commandContext, ...$args)
    {
        return null;
    }

    public function isRetryable(): bool
    {
        return false;
    }

    public function getName(): string
    {
        return $this->name;
    }
}

class JournalFailingJobCommand implements CommandInterface
{
    private JobFailureCollector $collector;
    private ?JobEntityForJournalTest $job;
    private \Throwable $failure;

    public function __construct(JobFailureCollector $collector, ?JobEntityForJournalTest $job, \Throwable $failure)
    {
        $this->collector = $collector;
        $this->job = $job;
        $this->failure = $failure;
    }

    public function execute(CommandContext $commandContext, ...$args)
    {
        if ($this->job !== null) {
            $this->collector->setJob($this->job);
        }
        throw $this->failure;
    }

    public function isRetryable(): bool
    {
        return false;
    }
}

class JobEntityForJournalTest extends TimerEntity
{
}

class JournalSuccessJobCommandExecutor implements \Jabe\Impl\Interceptor\CommandExecutorInterface
{
    public int $attempts = 0;

    public function execute(CommandInterface $command, ...$args)
    {
        $this->attempts++;
        return null;
    }

    public function setState(...$args): void
    {
    }

    public function getState(): array
    {
        return [];
    }
}

class JournalFailingJobExecutor implements \Jabe\Impl\Interceptor\CommandExecutorInterface
{
    public function execute(CommandInterface $command, ...$args)
    {
        if ($command instanceof FailedJobListener) {
            return null;
        }
        if ($command instanceof JournalFailingJobCommand) {
            return $command->execute(new JournalTestCommandContext(new JournalTestConfiguration()));
        }
        return null;
    }

    public function setState(...$args): void
    {
    }

    public function getState(): array
    {
        return [];
    }
}

class FakeJournalExecution
{
    public string $eventName = 'start';
    public bool $canceled = false;
    public ?string $activityInstanceId = 'ai-1';
    public string $id = 'exec-1';
    public string $processInstanceId = 'pi-1';
    public string $processDefinitionId = 'pd-1';
    public ?string $businessKey = 'bk-1';
    public $activity;
    public $processDefinition;

    public function getEventName(): string { return $this->eventName; }
    public function isCanceled(): bool { return $this->canceled; }
    public function getActivityInstanceId(): ?string { return $this->activityInstanceId; }
    public function getId(): string { return $this->id; }
    public function getProcessInstanceId(): string { return $this->processInstanceId; }
    public function getProcessInstance(): FakeJournalExecution { return $this; }
    public function getProcessDefinitionId(): string { return $this->processDefinitionId; }
    public function getBusinessKey(): ?string { return $this->businessKey; }
    public function getCurrentActivityId(): ?string { return $this->activity ? $this->activity->getId() : null; }
    public function getCurrentActivityName(): ?string { return $this->activity ? $this->activity->getName() : null; }
    public function getActivity() { return $this->activity; }
    public function getProcessDefinition() { return $this->processDefinition; }
}

class FakeJournalActivity
{
    public function getId(): string { return 'task-1'; }
    public function getName(): string { return 'Task One'; }
    public function getProperty(?string $name) { return $name === 'type' ? 'serviceTask' : null; }
}

class FakeJournalProcessDefinition
{
    public function getId(): string { return 'pd-1'; }
    public function getKey(): string { return 'demo'; }
    public function getName(): string { return 'Demo Process'; }
}

class JournalLoggingInterceptorsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        MdcAccess::clear();
        while (Context::getCommandContext() !== null) {
            Context::removeCommandContext();
        }
        while (Context::getCommandInvocationContext() !== null) {
            Context::removeCommandInvocationContext();
        }
        while (Context::getProcessEngineConfiguration() !== null) {
            Context::removeProcessEngineConfiguration();
        }
        Context::removeJobExecutorContext();
    }

    protected function tearDown(): void
    {
        MdcAccess::clear();
        while (Context::getCommandContext() !== null) {
            Context::removeCommandContext();
        }
        while (Context::getCommandInvocationContext() !== null) {
            Context::removeCommandInvocationContext();
        }
        while (Context::getProcessEngineConfiguration() !== null) {
            Context::removeProcessEngineConfiguration();
        }
        Context::removeJobExecutorContext();
        parent::tearDown();
    }

    public function testNullSinkIsNoOpAndSinkExceptionIsContained(): void
    {
        $configuration = new JournalTestConfiguration();
        $this->assertNull($configuration->getJournalEventSink());
        JournalEventEmitter::emit($configuration, 'process.started', ['process_instance_id' => 'pi-1']);
        $sink = new CapturingJournalSink();
        $configuration->setJournalEventSink($sink);
        JournalEventEmitter::emit($configuration, 'process.started', ['process_instance_id' => 'pi-1']);
        $this->assertCount(1, $sink->events);
        $this->assertSame('process.started', $sink->events[0]['event']);
        $this->assertSame('pi-1', $sink->events[0]['payload']['process_instance_id']);

        $configuration->setJournalEventSink(new ThrowingJournalSink());
        JournalEventEmitter::emit($configuration, 'process.completed', ['process_instance_id' => 'pi-1']);
        $this->assertTrue(true);
    }

    public function testEventContractRedactionAndBounds(): void
    {
        $configuration = new JournalTestConfiguration();
        $sink = new CapturingJournalSink();
        $configuration->setJournalEventSink($sink);

        $stackLines = [];
        for ($i = 0; $i < 40; $i++) {
            $stackLines[] = 'frame ' . $i;
        }
        $error = new \RuntimeException('boom password=secret-token', 12, new \LogicException('cause ' . 'x'));
        $events = [];
        JournalEventEmitter::emit($configuration, 'command.failed', [
            'status' => 'failed',
            'unknown_top_level' => 'drop-me',
            'variables' => ['secret' => 'value'],
            'payload' => 'value',
            'details' => [
                'safe' => 'ok',
                'password' => 'secret',
                'token' => 'secret-token',
                'authorization' => 'Bearer secret',
                'note' => 'token=secret-value',
                'variables' => ['a' => 'b'],
                'nested' => ['secret' => 'shh', 'safe' => 'yes'],
                'long' => str_repeat('z', 5000),
            ],
            'error' => [
                'class' => 'RuntimeException',
                'message' => 'password=secret-token failed',
                'code' => 12,
                'cause_chain' => 'token=cause-secret',
                'stack' => implode("\n", $stackLines),
                'extra' => 'drop',
            ],
        ]);
        $event = $sink->events[0]['payload'];
        $this->assertSame('command.failed', $event['stage']);
        $this->assertSame('failure', $event['status']);
        $this->assertArrayNotHasKey('unknown_top_level', $event);
        $this->assertArrayNotHasKey('variables', $event);
        $this->assertArrayNotHasKey('payload', $event);
        $this->assertSame('ok', $event['details']['safe']);
        $this->assertSame('[redacted]', $event['details']['password']);
        $this->assertSame('[redacted]', $event['details']['token']);
        $this->assertSame('[redacted]', $event['details']['authorization']);
        $this->assertSame('[redacted]', $event['details']['variables']);
        $this->assertStringNotContainsString('secret', (string) $event['details']['note']);
        $this->assertSame('[redacted]', $event['details']['nested']['secret']);
        $this->assertLessThanOrEqual(2048, strlen($event['details']['long']));
        $this->assertSame(['class', 'message', 'code', 'fingerprint', 'cause_chain', 'stack', 'retryable', 'service'], array_keys($event['error']));
        $this->assertStringNotContainsString('secret-token', $event['error']['message']);
        $this->assertStringContainsString('[redacted]', $event['error']['message']);
        $this->assertStringNotContainsString('cause-secret', (string) $event['error']['cause_chain']);
        $this->assertLessThanOrEqual(30, count(explode("\n", $event['error']['stack'])));
        $this->assertLessThanOrEqual(16384, strlen((string) json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $event['timestamp']);
        $this->assertSame('unknown', JournalEventSanitizer::normalizeStatus('not-a-status'));
    }

    public function testCommandLifecycleEventsAndErrorContext(): void
    {
        $configuration = new JournalTestConfiguration();
        $sink = new CapturingJournalSink();
        $configuration->setJournalEventSink($sink);
        $listener = new JournalCommandContextListener();

        $context = new JournalTestCommandContext($configuration);
        $command = new JournalNoopCommand('start_process_by_key');
        JournalCommandContextListener::emitStarted($context, $configuration, $command);
        $this->assertCount(1, $sink->events);
        $this->assertSame('command.started', $sink->events[0]['event']);
        $this->assertSame('JournalNoopCommand', $sink->events[0]['payload']['details']['command']);
        $this->assertNotEmpty($sink->events[0]['payload']['command_id']);
        $this->assertSame('running', $sink->events[0]['payload']['status']);
        $listener->onCommandContextSucceeded($context);
        $this->assertCount(2, $sink->events);
        $this->assertSame('command.completed', $sink->events[1]['event']);
        $this->assertSame('success', $sink->events[1]['payload']['status']);
        $this->assertIsNumeric($sink->events[1]['payload']['duration_ms']);

        $failedContext = new JournalTestCommandContext($configuration);
        JournalCommandContextListener::emitStarted($failedContext, $configuration, $command);
        $failure = new \RuntimeException('delegate failed password=topsecret', 77, new \LogicException('root cause'));
        $listener->onCommandFailed($failedContext, $failure);
        $failedEvent = $sink->events[count($sink->events) - 1];
        $this->assertSame('command.failed', $failedEvent['event']);
        $this->assertSame('failure', $failedEvent['payload']['status']);
        $this->assertSame('RuntimeException', $failedEvent['payload']['error']['class']);
        $this->assertStringNotContainsString('topsecret', $failedEvent['payload']['error']['message']);
        $this->assertNotEmpty($failedEvent['payload']['error']['cause_chain']);
        $this->assertNotEmpty($failedEvent['payload']['error']['stack']);
    }

    public function testCommandCompletionWaitsForCommitAndNestedFrames(): void
    {
        $configuration = new JournalTestConfiguration();
        $sink = new CapturingJournalSink();
        $configuration->setJournalEventSink($sink);
        $listener = new JournalCommandContextListener();
        $context = new JournalTestCommandContext($configuration);
        $command = new JournalNoopCommand('nested');

        $outerFrame = JournalCommandContextListener::emitStarted($context, $configuration, $command);
        $this->assertCount(1, $sink->events);
        $listener->onCommandContextClose($context);
        $this->assertCount(1, $sink->events, 'Close listener alone does not complete before commit');

        $nestedFrame = JournalCommandContextListener::emitStarted($context, $configuration, $command, false);
        $this->assertNotSame($outerFrame['id'], $nestedFrame['id']);
        $this->assertCount(2, $sink->events);
        JournalCommandContextListener::emitFrameCompleted($context, $nestedFrame);
        $this->assertSame('command.completed', $sink->events[2]['event']);
        $this->assertSame($nestedFrame['id'], $sink->events[2]['payload']['command_id']);

        $listener->onCommandContextSucceeded($context);
        $this->assertSame('command.completed', $sink->events[3]['event']);
        $this->assertSame($outerFrame['id'], $sink->events[3]['payload']['command_id']);
        $listener->onCommandContextSucceeded($context);
        $this->assertCount(4, $sink->events, 'Duplicate completion is suppressed');
    }

    public function testProcessAndActivityLifecycleEventsWithParseListener(): void
    {
        $configuration = new JournalTestConfiguration();
        $sink = new CapturingJournalSink();
        $configuration->setJournalEventSink($sink);

        $processDefinition = new ProcessDefinitionEntity();
        $processDefinition->setId('pd-1');
        $processDefinition->setKey('demo');
        $processDefinition->setName('Demo Process');
        $activity = new ActivityImpl('task-1', $processDefinition);
        $activity->setName('Task One');
        $activity->setProperty('type', 'serviceTask');
        $parser = new JournalBpmnParseListener($configuration);
        $element = new Element(null, 'process', 'process', [], 1, 1);
        $parser->parseProcess($element, $processDefinition);
        $parser->parseServiceTask($element, $processDefinition, $activity);
        $this->assertNotEmpty($processDefinition->getBuiltInListeners(PvmEvent::EVENTNAME_START));
        $this->assertNotEmpty($activity->getBuiltInListeners(PvmEvent::EVENTNAME_END));

        $execution = new FakeJournalExecution();
        $execution->activity = new FakeJournalActivity();
        $execution->processDefinition = new FakeJournalProcessDefinition();
        $listener = new JournalExecutionListener($configuration, 'process');
        $listener->notify($execution);
        $execution->eventName = 'end';
        $listener->notify($execution);
        $activityListener = new JournalExecutionListener($configuration, 'activity');
        $execution->eventName = 'start';
        $activityListener->notify($execution);
        $execution->eventName = 'end';
        $activityListener->notify($execution);
        $execution->canceled = true;
        $execution->eventName = 'end';
        $activityListener->notify($execution);

        $names = array_map(static fn (array $entry): string => $entry['event'], $sink->events);
        $this->assertContains('process.started', $names);
        $this->assertContains('process.completed', $names);
        $this->assertContains('activity.started', $names);
        $this->assertContains('activity.completed', $names);
        $this->assertContains('activity.canceled', $names);
        $completed = $this->findEvent($sink->events, 'activity.completed');
        $this->assertSame('task-1', $completed['payload']['activity_id']);
        $this->assertSame('Task One', $completed['payload']['activity_name']);
        $this->assertSame('serviceTask', $completed['payload']['activity_type']);
        $this->assertSame('pi-1', $completed['payload']['process_instance_id']);
        $this->assertIsNumeric($completed['payload']['duration_ms']);
    }

    public function testParseListenerDoesNothingWhenSinkIsNull(): void
    {
        $configuration = new JournalTestConfiguration();
        $processDefinition = new ProcessDefinitionEntity();
        $activity = new ActivityImpl('task-1', $processDefinition);
        $parser = new JournalBpmnParseListener($configuration);
        $element = new Element(null, 'process', 'process', [], 1, 1);
        $parser->parseProcess($element, $processDefinition);
        $parser->parseServiceTask($element, $processDefinition, $activity);
        $this->assertEmpty($processDefinition->getBuiltInListeners(PvmEvent::EVENTNAME_START));
        $this->assertEmpty($activity->getBuiltInListeners(PvmEvent::EVENTNAME_START));
    }

    public function testMdcContextNestedRestoreAndClear(): void
    {
        $configuration = new JournalTestConfiguration();
        $context = new \Jabe\Impl\Interceptor\ProcessDataContext($configuration);
        $this->assertTrue($context->isMdcHandlingEnabled());

        $outer = $this->getMockBuilder(ExecutionEntity::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getActivityId', 'getProcessDefinitionId', 'getProcessInstanceId', 'getTenantId', 'getBusinessKey'])
            ->getMock();
        $outer->method('getActivityId')->willReturn('activity-outer');
        $outer->method('getProcessDefinitionId')->willReturn('def-1');
        $outer->method('getProcessInstanceId')->willReturn('pi-1');
        $outer->method('getTenantId')->willReturn(null);
        $outer->method('getBusinessKey')->willReturn('bk-1');

        $inner = $this->getMockBuilder(ExecutionEntity::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getActivityId', 'getProcessDefinitionId', 'getProcessInstanceId', 'getTenantId', 'getBusinessKey'])
            ->getMock();
        $inner->method('getActivityId')->willReturn('activity-inner');
        $inner->method('getProcessDefinitionId')->willReturn('def-1');
        $inner->method('getProcessInstanceId')->willReturn('pi-1');
        $inner->method('getTenantId')->willReturn(null);
        $inner->method('getBusinessKey')->willReturn('bk-1');

        $this->assertTrue($context->pushSection($outer));
        $this->assertSame('activity-outer', MdcAccess::get('activityId'));
        $this->assertSame('pi-1', MdcAccess::get('processInstanceId'));
        $this->assertSame('def-1', MdcAccess::get('processDefinitionId'));

        $this->assertTrue($context->pushSection($inner));
        $this->assertSame('activity-inner', MdcAccess::get('activityId'));
        $this->assertSame('pi-1', MdcAccess::get('processInstanceId'));

        $context->popSection();
        $this->assertSame('activity-outer', MdcAccess::get('activityId'));
        $this->assertSame('pi-1', MdcAccess::get('processInstanceId'));

        $context->popSection();
        $this->assertNull(MdcAccess::get('activityId'));
        $this->assertNull(MdcAccess::get('processInstanceId'));

        MdcAccess::put('processInstanceId', 'leftover');
        MdcAccess::clear();
        $this->assertSame([], MdcAccess::all());

        $stack = new \Jabe\Impl\Interceptor\ProcessDataStack('activityId');
        $stack->pushCurrentValue(null);
        $this->assertNull($stack->getCurrentValue());
    }

    public function testSuccessJobEventsAndSinkFailureContainment(): void
    {
        $configuration = new JournalTestConfiguration();
        $sink = new CapturingJournalSink();
        $configuration->setJournalEventSink($sink);
        $collector = new JobFailureCollector('job-1');
        $executor = new JournalSuccessJobCommandExecutor();
        ExecuteJobHelper::executeJobInWorker(
            'job-1',
            $executor,
            $collector,
            new JournalNoopCommand('job'),
            $configuration
        );
        $names = array_map(static fn (array $entry): string => $entry['event'], $sink->events);
        $this->assertContains('job.execution.started', $names);
        $this->assertContains('job.execution.completed', $names);
        $started = $this->findEvent($sink->events, 'job.execution.started');
        $this->assertSame('job-1', $started['payload']['job_id']);
        $this->assertSame('running', $started['payload']['status']);

        $throwingConfig = new JournalTestConfiguration();
        $throwingConfig->setJournalEventSink(new ThrowingJournalSink());
        $collector2 = new JobFailureCollector('job-2');
        ExecuteJobHelper::executeJobInWorker(
            'job-2',
            new JournalSuccessJobCommandExecutor(),
            $collector2,
            new JournalNoopCommand('job'),
            $throwingConfig
        );
        $property = new \ReflectionProperty(JobFailureCollector::class, 'completionEventEmitted');
        $property->setAccessible(true);
        $this->assertTrue($property->getValue($collector2));
    }

    public function testFailedJobEventsRetryAndIncident(): void
    {
        $configuration = new JournalTestConfiguration();
        $sink = new CapturingJournalSink();
        $configuration->setJournalEventSink($sink);

        $retryJob = new JobEntityForJournalTest();
        $retryJob->setId('job-retry');
        $retryJob->setRetries(2);
        $retryJob->setJobHandlerType('timer-transition');
        $retryJob->setProcessInstanceId('pi-job');
        $retryJob->setProcessDefinitionId('pd-job');
        $retryJob->setProcessDefinitionKey('demo');
        $retryJob->setActivityId('task-job');
        $collector = new JobFailureCollector('job-retry');
        $failure = new \RuntimeException('job failed password=secret', 0, new \LogicException('job root cause'));
        ExecuteJobHelper::executeJobInWorker(
            'job-retry',
            new JournalFailingJobExecutor(),
            $collector,
            new JournalFailingJobCommand($collector, $retryJob, $failure),
            $configuration
        );
        $names = array_map(static fn (array $entry): string => $entry['event'], $sink->events);
        $this->assertContains('job.execution.failed', $names);
        $this->assertContains('job.retry', $names);
        $failed = $this->findEvent($sink->events, 'job.execution.failed');
        $this->assertSame('RuntimeException', $failed['payload']['error']['class']);
        $this->assertStringNotContainsString('secret', $failed['payload']['error']['message']);
        $this->assertNotEmpty($failed['payload']['error']['cause_chain'] ?? []);
        $retry = $this->findEvent($sink->events, 'job.retry');
        $this->assertSame('job-retry', $retry['payload']['job_id']);
        $this->assertSame('timer-transition', $retry['payload']['details']['job_type']);

        $sink->events = [];
        $incidentJob = new JobEntityForJournalTest();
        $incidentJob->setId('job-incident');
        $incidentJob->setRetriesFromPersistence(0);
        $incidentJob->setJobHandlerType('async-continuation');
        $collector2 = new JobFailureCollector('job-incident');
        ExecuteJobHelper::executeJobInWorker(
            'job-incident',
            new JournalFailingJobExecutor(),
            $collector2,
            new JournalFailingJobCommand($collector2, $incidentJob, $failure),
            $configuration
        );
        $incidentNames = array_map(static fn (array $entry): string => $entry['event'], $sink->events);
        $this->assertContains('job.execution.failed', $incidentNames);
        $this->assertContains('job.incident', $incidentNames);
    }

    public function testTimerFiredAndRescheduledEvents(): void
    {
        $configuration = new JournalTestConfiguration();
        $sink = new CapturingJournalSink();
        $configuration->setJournalEventSink($sink);

        $timer = new TimerEntity();
        $timer->setId('timer-1');
        $timer->setJobHandlerType('timer-transition');
        $timer->setProcessInstanceId('pi-timer');
        $timer->setProcessDefinitionId('pd-timer');
        $timer->setActivityId('timer-task');
        $timer->setRepeat('R/PT1M');

        $handler = new class extends \Jabe\Impl\JobExecutor\TimerEventJobHandler {
            public function getType(): ?string { return 'test'; }
            public function execute(\Jabe\Impl\JobExecutor\JobHandlerConfigurationInterface $configuration, ?ExecutionEntity $execution, CommandContext $commandContext, ?string $tenantId, ...$args): void {}
            public function fire(CommandContext $commandContext, $configuration): void { $this->emitTimerFired($commandContext, $configuration); }
        };
        $context = new JournalTestCommandContext($configuration);
        // Add a current job via the public setter with a fresh timer entity.
        $job = new TimerEntity();
        $job->setId('timer-1');
        $job->setJobHandlerType('timer-transition');
        $job->setProcessInstanceId('pi-timer');
        $job->setProcessDefinitionId('pd-timer');
        $job->setActivityId('timer-task');
        $context->setCurrentJob($job);
        $config = new \Jabe\Impl\JobExecutor\TimerJobConfiguration();
        $config->setTimerElementKey('timer-task');
        $handler->fire($context, $config);
        $fired = $this->findEvent($sink->events, 'timer.fired');
        $this->assertSame('timer-1', $fired['payload']['job_id']);
        $this->assertSame('pi-timer', $fired['payload']['process_instance_id']);
        $this->assertSame('timer-task', $fired['payload']['details']['timer_element_key']);

        $jobManager = $this->getMockBuilder(JobManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['schedule'])
            ->getMock();
        $contextWithJobManager = $this->getMockBuilder(JournalTestCommandContext::class)
            ->setConstructorArgs([$configuration])
            ->onlyMethods(['getJobManager'])
            ->getMock();
        $contextWithJobManager->method('getJobManager')->willReturn($jobManager);
        Context::setCommandContext($contextWithJobManager);
        Context::setProcessEngineConfiguration($configuration);
        $timer->createNewTimerJob('2026-12-24 10:00:00');
        $rescheduled = $this->findEvent($sink->events, 'timer.rescheduled');
        $this->assertSame('timer-1', $rescheduled['payload']['job_id']);
        $this->assertSame('2026-12-24 10:00:00', $rescheduled['payload']['details']['new_due_date']);
        $this->assertSame('R/PT1M', $rescheduled['payload']['details']['repeat']);
    }

    private function findEvent(array $events, string $name): array
    {
        foreach ($events as $entry) {
            if ($entry['event'] === $name) {
                return $entry;
            }
        }
        $this->fail('Missing journal event ' . $name);
    }
}
