<?php

namespace Jabe\Impl\Journal;

/**
 * Optional additive sink for execution journal events.
 *
 * Implementations must be best-effort: Jabe catches any exception raised by
 * emit() and never lets a journal sink affect command, job or process behavior.
 */
interface JournalEventSinkInterface
{
    public function emit(string $event, array $payload): void;
}
