<?php

namespace Jabe\Impl\Interceptor;

use Jabe\Commons\Logging\MdcAccess;

class ProcessDataStack
{
    protected $mdcName;
    protected $deque = [];

    private const NULL_VALUE = "~NULL_VALUE~";

    /**
     * @param mdcName is optional. If present, any additions to a stack will also be reflected in the MDC context
     */
    public function __construct(?string $mdcName)
    {
        $this->mdcName = $mdcName;
    }

    public function isEmpty(): bool
    {
        return empty($this->deque);
    }

    public function getCurrentValue(): ?string
    {
        if (!empty($this->deque)) {
            $value = $this->deque[0];
            return $value === self::NULL_VALUE ? null : $value;
        }
        return null;
    }

    public function pushCurrentValue(?string $value): void
    {
        array_unshift($this->deque, $value ?? self::NULL_VALUE);

        $this->updateMdcWithCurrentValue();
    }

    /**
     * @return bool true if a value was obtained from the mdc
     *   and added to the stack
     */
    public function pushCurrentValueFromMdc(): bool
    {
        if (ProcessDataContext::isNotBlank($this->mdcName)) {
            $mdcValue = MdcAccess::get($this->mdcName);

            array_unshift($this->deque, $mdcValue ?? self::NULL_VALUE);
            return true;
        } else {
            return false;
        }
    }

    public function removeCurrentValue(): void
    {
        array_shift($this->deque);

        $this->updateMdcWithCurrentValue();
    }

    public function clearMdcProperty(): void
    {
        if (ProcessDataContext::isNotBlank($this->mdcName)) {
            MdcAccess::remove($this->mdcName);
        }
    }

    public function updateMdcWithCurrentValue(): void
    {
        if (ProcessDataContext::isNotBlank($this->mdcName)) {
            $currentValue = $this->getCurrentValue();

            if ($currentValue === null) {
                MdcAccess::remove($this->mdcName);
            } else {
                MdcAccess::put($this->mdcName, $currentValue);
            }
        }
    }
}
