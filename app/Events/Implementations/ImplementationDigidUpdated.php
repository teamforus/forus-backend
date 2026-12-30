<?php

namespace App\Events\Implementations;

use App\Models\Implementation;
use Illuminate\Foundation\Events\Dispatchable;

class ImplementationDigidUpdated
{
    use Dispatchable;

    /**
     * @param Implementation $implementation
     * @param array $previousValues
     */
    public function __construct(
        protected Implementation $implementation,
        protected array $previousValues,
    ) {
    }

    /**
     * @return Implementation
     */
    public function getImplementation(): Implementation
    {
        return $this->implementation;
    }

    /**
     * @return array
     */
    public function getPreviousValues(): array
    {
        return $this->previousValues;
    }
}
