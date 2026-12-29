<?php

namespace App\Modules\VoucherPass\Enums;

enum VoucherPassAccessType: string
{
    case Owned = 'owned';
    case Shared = 'shared';
}
