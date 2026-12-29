<?php

namespace App\Models\Enums;

enum PassReservationProfileMode: string
{
    case Prefill = 'prefill';
    case Locked = 'locked';

    /**
     * @return bool
     */
    public function isLocked(): bool
    {
        return $this === self::Locked;
    }
}
