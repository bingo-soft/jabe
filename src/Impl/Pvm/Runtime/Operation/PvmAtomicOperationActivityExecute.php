<?php

namespace Jabe\Impl\Pvm\Runtime\Operation;

use Jabe\Impl\Pvm\{
    PvmException,
    PvmLogger
};
use Jabe\Impl\Pvm\Runtime\{
    CallbackInterface,
    PvmExecutionImpl
};
use Jabe\Impl\Util\ActivityBehaviorUtil;
use Jabe\Impl\Core\Delegate\CoreActivityBehaviorInterface;
use Jabe\Impl\Core\Instance\CoreExecution;
use Jabe\Impl\Journal\JournalEventEmitter;

class PvmAtomicOperationActivityExecute implements PvmAtomicOperationInterface
{
    use BasePvmAtomicOperationTrait;

    //private final static PvmLogger LOG = PvmLogger.PVM_LOGGER;

    public function isAsync(PvmExecutionImpl $execution): bool
    {
        return false;
    }

    public function execute(PvmExecutionImpl $execution, ...$args): void
    {
        $execution->activityInstanceStarted();
        $execution->continueIfExecutionDoesNotAffectNextOperation(new class () implements CallbackInterface {
            public function callback($execution)
            {
                if ($execution->getActivity()->isScope()) {
                    $execution->dispatchEvent(null);
                }
                return null;
            }
        }, new class ($this) implements CallbackInterface {

            private $op;

            public function __construct(PvmAtomicOperationActivityExecute $op)
            {
                $this->op = $op;
            }

            public function callback($execution)
            {
                $activityBehavior = $this->op->getActivityBehavior($execution);

                $activity = $execution->getActivity();
                //LOG.debugExecutesActivity(execution, activity, activityBehavior.getClass().getName());

                try {
                    $activityBehavior->execute($execution);
                } catch (\Throwable $e) {
                    try {
                        $payload = JournalEventEmitter::executionPayload($execution, ['status' => 'failure']);
                        $payload['error'] = JournalEventEmitter::errorPayload($e);
                        JournalEventEmitter::emitWithContext('activity.failed', $payload);
                    } catch (\Throwable $ignored) {
                    }
                    throw new PvmException("couldn't execute activity <" . $activity->getProperty("type") . " id=\"" . $activity->getId() . "\" ...>: " . $e->getMessage(), $e);
                }
                return null;
            }
        }, $execution);
    }

    public function getActivityBehavior(CoreExecution $execution): CoreActivityBehaviorInterface
    {
        return ActivityBehaviorUtil::getActivityBehavior($execution);
    }

    public function getCanonicalName(): ?string
    {
        return "activity-execute";
    }

    public function isAsyncCapable(): bool
    {
        return false;
    }
}
