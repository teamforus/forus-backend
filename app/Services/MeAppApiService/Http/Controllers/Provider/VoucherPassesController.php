<?php

namespace App\Services\MeAppApiService\Http\Controllers\Provider;

use App\Http\Controllers\Controller;
use App\Services\MeAppApiService\Http\Controllers\Provider\Traits\ResolvesVoucherPassCheckout;
use App\Services\MeAppApiService\Http\Requests\Provider\VoucherPasses\CheckoutVoucherPassRequest;
use App\Services\MeAppApiService\Http\Resources\Provider\VoucherPasses\VoucherPassResource;

class VoucherPassesController extends Controller
{
    use ResolvesVoucherPassCheckout;

    /**
     * Show the checkout actions available with this pass.
     *
     * @param CheckoutVoucherPassRequest $request
     * @param string $pass_code
     * @return VoucherPassResource
     */
    public function show(CheckoutVoucherPassRequest $request, string $pass_code): VoucherPassResource
    {
        return new VoucherPassResource($this->resolvePassCheckout($request, $pass_code)->summary());
    }
}
