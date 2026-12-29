<?php

namespace App\Modules\ProductReservation\Data;

use App\Models\FundProviderProduct;
use App\Models\Product;
use App\Models\Voucher;
use App\Modules\VoucherPass\Models\VoucherPass;

final readonly class ProductReservationSelection
{
    /**
     * @param Product $product
     * @param Voucher $voucher
     * @param VoucherPass|null $pass
     * @param FundProviderProduct|null $approval
     * @param ProductReservationQuote $quote
     */
    public function __construct(
        public Product $product,
        public Voucher $voucher,
        public ?VoucherPass $pass,
        public ?FundProviderProduct $approval,
        public ProductReservationQuote $quote,
    ) {
    }
}
