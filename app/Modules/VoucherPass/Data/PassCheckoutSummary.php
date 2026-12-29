<?php

namespace App\Modules\VoucherPass\Data;

final readonly class PassCheckoutSummary
{
    /**
     * @param int $passId
     * @param bool $canChargeAmount
     * @param int<0, max> $redeemableReservationsCount
     * @param int<0, max> $purchasableProductsCount
     */
    public function __construct(
        public int $passId,
        public bool $canChargeAmount,
        public int $redeemableReservationsCount,
        public int $purchasableProductsCount,
    ) {
    }
}
