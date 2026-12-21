<?php

namespace App\Models\Enums;

enum ProductPaymentSource: string
{
    case Voucher = 'voucher';
    case External = 'external';
}
