<?php

namespace App\Services\MeAppApiService\Http\Controllers\Provider\Traits;

use App\Modules\VoucherPass\Services\VoucherPassCheckout;
use App\Services\MeAppApiService\Http\Requests\Provider\Vouchers\CheckoutVoucherRequest;

trait ResolvesVoucherPassCheckout
{
    /**
     * @param CheckoutVoucherRequest $request
     * @param string $passCode
     * @return VoucherPassCheckout
     */
    private function resolvePassCheckout(
        CheckoutVoucherRequest $request,
        string $passCode,
    ): VoucherPassCheckout {
        return VoucherPassCheckout::forScan($request->identity(), $request->validated('organization_id'), $passCode);
    }
}
