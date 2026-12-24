<?php

namespace Jabe\Impl\Interceptor;

/**
 * Optional companion to CommandContextListenerInterface that is invoked only
 * after the command context transactions and sessions closed successfully.
 */
interface CommandContextSuccessListenerInterface
{
    public function onCommandContextSucceeded(CommandContext $commandContext): void;
}
