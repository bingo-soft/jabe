<?php

namespace Jabe\Impl\Bpmn\Parser;

use Jabe\Impl\Cfg\ProcessEngineConfigurationImpl;
use Jabe\Impl\Journal\JournalExecutionListener;
use Jabe\Impl\Persistence\Entity\ProcessDefinitionEntity;
use Jabe\Impl\Pvm\PvmEvent;
use Jabe\Impl\Pvm\Process\{
    ActivityImpl,
    ScopeImpl,
    TransitionImpl
};
use Jabe\Impl\Variable\VariableDeclaration;
use Sax\Element;

/**
 * Registers additive journal execution listeners on process definitions and
 * activities. When no journal sink is configured, no listeners are added.
 */
class JournalBpmnParseListener extends AbstractBpmnParseListener
{
    private ?ProcessEngineConfigurationImpl $configuration = null;
    private array $processListeners = [];
    private array $activityListeners = [];

    public function __construct(?ProcessEngineConfigurationImpl $configuration = null)
    {
        $this->configuration = $configuration;
    }

    public function parseProcess(Element $processElement, ProcessDefinitionEntity $processDefinition): void
    {
        try {
            if (!$this->isEnabled()) {
                return;
            }
            $key = spl_object_id($processDefinition);
            $listener = $this->processListeners[$key]
                ?? ($this->processListeners[$key] = new JournalExecutionListener($this->configuration, 'process'));
            $processDefinition->addBuiltInListener(PvmEvent::EVENTNAME_START, $listener, 0);
            $processDefinition->addBuiltInListener(PvmEvent::EVENTNAME_END, $listener);
        } catch (\Throwable $ignored) {
        }
    }

    public function parseStartEvent(Element $startEventElement, ScopeImpl $scope, ActivityImpl $startEventActivity): void
    {
        $this->addActivityListeners($startEventActivity);
    }

    public function parseExclusiveGateway(Element $exclusiveGwElement, ScopeImpl $scope, ActivityImpl $activity): void
    {
        $this->addActivityListeners($activity);
    }

    public function parseInclusiveGateway(Element $inclusiveGwElement, ScopeImpl $scope, ActivityImpl $activity): void
    {
        $this->addActivityListeners($activity);
    }

    public function parseParallelGateway(Element $parallelGwElement, ScopeImpl $scope, ActivityImpl $activity): void
    {
        $this->addActivityListeners($activity);
    }

    public function parseScriptTask(Element $scriptTaskElement, ScopeImpl $scope, ActivityImpl $activity): void
    {
        $this->addActivityListeners($activity);
    }

    public function parseServiceTask(Element $serviceTaskElement, ScopeImpl $scope, ActivityImpl $activity): void
    {
        $this->addActivityListeners($activity);
    }

    public function parseBusinessRuleTask(Element $businessRuleTaskElement, ScopeImpl $scope, ActivityImpl $activity): void
    {
        $this->addActivityListeners($activity);
    }

    public function parseTask(Element $taskElement, ScopeImpl $scope, ActivityImpl $activity): void
    {
        $this->addActivityListeners($activity);
    }

    public function parseManualTask(Element $manualTaskElement, ScopeImpl $scope, ActivityImpl $activity): void
    {
        $this->addActivityListeners($activity);
    }

    public function parseUserTask(Element $userTaskElement, ScopeImpl $scope, ActivityImpl $activity): void
    {
        $this->addActivityListeners($activity);
    }

    public function parseEndEvent(Element $endEventElement, ScopeImpl $scope, ActivityImpl $activity): void
    {
        $this->addActivityListeners($activity);
    }

    public function parseSubProcess(Element $subProcessElement, ScopeImpl $scope, ActivityImpl $activity): void
    {
        $this->addActivityListeners($activity);
    }

    public function parseCallActivity(Element $callActivityElement, ScopeImpl $scope, ActivityImpl $activity): void
    {
        $this->addActivityListeners($activity);
    }

    public function parseSendTask(Element $sendTaskElement, ScopeImpl $scope, ActivityImpl $activity): void
    {
        $this->addActivityListeners($activity);
    }

    public function parseReceiveTask(Element $receiveTaskElement, ScopeImpl $scope, ActivityImpl $activity): void
    {
        $this->addActivityListeners($activity);
    }

    public function parseTransaction(Element $transactionElement, ScopeImpl $scope, ActivityImpl $activity): void
    {
        $this->addActivityListeners($activity);
    }

    public function parseEventBasedGateway(Element $eventBasedGwElement, ScopeImpl $scope, ActivityImpl $activity): void
    {
        $this->addActivityListeners($activity);
    }

    public function parseIntermediateThrowEvent(Element $intermediateEventElement, ScopeImpl $scope, ActivityImpl $activity): void
    {
        $this->addActivityListeners($activity);
    }

    public function parseIntermediateCatchEvent(Element $intermediateEventElement, ScopeImpl $scope, ActivityImpl $activity): void
    {
        $this->addActivityListeners($activity);
    }

    public function parseBoundaryEvent(Element $boundaryEventElement, ScopeImpl $scopeElement, ActivityImpl $nestedActivity): void
    {
        $this->addActivityListeners($nestedActivity);
    }

    public function parseMultiInstanceLoopCharacteristics(
        Element $activityElement,
        Element $multiInstanceLoopCharacteristicsElement,
        ActivityImpl $activity
    ): void {
        $this->addActivityListeners($activity);
    }

    protected function addActivityListeners(ActivityImpl $activity): void
    {
        try {
            if (!$this->isEnabled()) {
                return;
            }
            $key = spl_object_id($activity);
            $listener = $this->activityListeners[$key]
                ?? ($this->activityListeners[$key] = new JournalExecutionListener($this->configuration, 'activity'));
            $activity->addBuiltInListener(PvmEvent::EVENTNAME_START, $listener, 0);
            $activity->addBuiltInListener(PvmEvent::EVENTNAME_END, $listener);
        } catch (\Throwable $ignored) {
        }
    }

    private function isEnabled(): bool
    {
        try {
            if ($this->configuration !== null) {
                return $this->configuration->getJournalEventSink() !== null;
            }
        } catch (\Throwable $ignored) {
        }
        return false;
    }
}
