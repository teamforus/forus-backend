<?php

namespace App\Services\MeAppApiService\Http\Controllers\Provider;

use App\Http\Controllers\Controller;
use App\Models\Voucher;
use App\Services\MeAppApiService\Http\Controllers\Provider\Traits\ResolvesDirectVoucherCheckout;
use App\Services\MeAppApiService\Http\Requests\Provider\Vouchers\CheckoutVoucherRequest;
use App\Services\MeAppApiService\Http\Resources\Provider\Vouchers\VoucherResource;
use Dedoc\Scramble\Attributes\Group;

#[Group('Vouchers')]
class VouchersController extends Controller
{
    use ResolvesDirectVoucherCheckout;

    /**
     * Get checkout options for a scanned voucher.
     *
     * @param CheckoutVoucherRequest $request
     * @param Voucher $voucher
     * @return VoucherResource
     */
    public function show(CheckoutVoucherRequest $request, Voucher $voucher): VoucherResource
    {
        return VoucherResource::create($voucher, [
            'summary' => $this->resolveVoucherCheckout($request, $voucher)->summary(),
        ]);
    }
}
