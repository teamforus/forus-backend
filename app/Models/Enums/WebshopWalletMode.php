<?php

namespace App\Models\Enums;

enum WebshopWalletMode: string
{
    case VouchersOnly = 'vouchers_only';
    case PassesOnly = 'passes_only';
    case BothVouchersPrimary = 'both_vouchers_primary';
    case BothPassesPrimary = 'both_passes_primary';
}
