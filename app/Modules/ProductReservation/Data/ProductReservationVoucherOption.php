<?php

namespace App\Modules\ProductReservation\Data;

use App\Models\Voucher;
use Carbon\Carbon;

final readonly class ProductReservationVoucherOption
{
    /**
     * @param Voucher $voucher
     * @param ProductReservationQuote $quote
     * @param int|null $remainingUses
     * @param Carbon|null $reservableExpireAt
     */
    public function __construct(
        public Voucher $voucher,
        public ProductReservationQuote $quote,
        public ?int $remainingUses,
        public ?Carbon $reservableExpireAt,
    ) {
    }
}
