<?php

namespace App\Models\Enums;

enum WebshopWalletMode: string
{
    case VouchersOnly = 'vouchers_only';
    case PassesOnly = 'passes_only';
    case BothVouchersPrimary = 'both_vouchers_primary';
    case BothPassesPrimary = 'both_passes_primary';

    /**
     * @return bool
     */
    public function allowsDirectVouchers(): bool
    {
        return $this !== self::PassesOnly;
    }

    /**
     * @return bool
     */
    public function allowsPasses(): bool
    {
        return $this !== self::VouchersOnly;
    }
}
