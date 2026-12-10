<?php

namespace App\Modules\Voucher\Data;

final readonly class VoucherCheckoutSummary
{
    /**
     * @param string|null $visibleBalance
     * @param bool $canChargeAmount
     * @param int<0, max> $redeemableReservationsCount
     * @param int<0, max> $purchasableProductsCount
     */
    public function __construct(
        public ?string $visibleBalance,
        public bool $canChargeAmount,
        public int $redeemableReservationsCount,
        public int $purchasableProductsCount,
    ) {
    }
}
