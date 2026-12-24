<?php

namespace Jabe\Impl\Interceptor;

use Jabe\Impl\ProcessEngineLogger;
use Jabe\Impl\Cmd\CommandLogger;
use Jabe\Impl\Journal\JournalEventEmitter;

class LogInterceptor extends CommandInterceptor
{
    //private static final CommandLogger LOG = ProcessEngineLogger.CMD_LOGGER;

    public function execute(CommandInterface $command, ...$args)
    {
        JournalEventEmitter::debugCommand('start', $command);
        $outcome = 'complete';
        try {
            if (empty($args) && !empty($this->getState())) {
                $args = $this->getState();
            }
            return $this->next->execute($command, ...$args);
        } catch (\Throwable $throwable) {
            $outcome = 'failed';
            throw $throwable;
        } finally {
            JournalEventEmitter::debugCommand($outcome, $command);
        }
    }
}
