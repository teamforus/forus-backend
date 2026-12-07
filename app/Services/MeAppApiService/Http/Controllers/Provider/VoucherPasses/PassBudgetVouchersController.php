<?php

namespace App\Services\MeAppApiService\Http\Controllers\Provider\VoucherPasses;

use App\Http\Controllers\Controller;
use App\Services\MeAppApiService\Http\Controllers\Provider\Traits\ResolvesVoucherPassCheckout;
use App\Services\MeAppApiService\Http\Requests\Provider\VoucherPasses\IndexPassCheckoutRequest;
use App\Services\MeAppApiService\Http\Resources\Provider\VoucherPasses\PassBudgetVoucherResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('VoucherPasses')]
class PassBudgetVouchersController extends Controller
{
    use ResolvesVoucherPassCheckout;

    /**
     * List vouchers available for a manual charge.
     *
     * @param IndexPassCheckoutRequest $request
     * @param string $pass_code
     * @return AnonymousResourceCollection
     */
    public function index(IndexPassCheckoutRequest $request, string $pass_code): AnonymousResourceCollection
    {
        $checkout = $this->resolvePassCheckout($request, $pass_code);
        $budgetVouchers = $checkout->chargeableBudgetVouchers()->orderBy('id');

        return PassBudgetVoucherResource::queryCollection($budgetVouchers, $request);
    }
}
