<?php

namespace App\Services\MeAppApiService\Http\Controllers\Provider\Traits;

use App\Models\Voucher;
use App\Modules\Voucher\Services\DirectVoucherCheckout;
use App\Services\MeAppApiService\Http\Requests\Provider\Vouchers\CheckoutVoucherRequest;

trait ResolvesDirectVoucherCheckout
{
    /**
     * @param CheckoutVoucherRequest $request
     * @param Voucher $voucher
     * @return DirectVoucherCheckout
     */
    private function resolveVoucherCheckout(
        CheckoutVoucherRequest $request,
        Voucher $voucher,
    ): DirectVoucherCheckout {
        return DirectVoucherCheckout::forScan($request->identity(), $request->validated('organization_id'), $voucher);
    }
}
