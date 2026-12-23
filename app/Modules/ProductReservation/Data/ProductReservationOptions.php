<?php

namespace App\Modules\ProductReservation\Data;

use App\Modules\VoucherPass\Models\VoucherPass;

final readonly class ProductReservationOptions
{
    /**
     * @param list<ProductReservationVoucherOption> $vouchers
     * @param list<int> $directVoucherIds
     * @param list<array{pass: VoucherPass, voucher_ids: list<int>, profile: ?ProductReservationProfile}> $passes
     */
    public function __construct(
        public array $vouchers = [],
        public array $directVoucherIds = [],
        public array $passes = [],
    ) {
    }
}
