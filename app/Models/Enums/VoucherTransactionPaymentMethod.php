<?php

namespace App\Models\Enums;

enum VoucherTransactionPaymentMethod: string
{
    case Cash = 'cash';
    case Card = 'card';
    case Other = 'other';
}
