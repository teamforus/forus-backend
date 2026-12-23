<?php

namespace App\Services\MeAppApiService\Http\Controllers\Provider\VoucherPasses;

use App\Http\Controllers\Controller;
use App\Services\MeAppApiService\Http\Controllers\Provider\Traits\ResolvesVoucherPassCheckout;
use App\Services\MeAppApiService\Http\Requests\Provider\VoucherPasses\StorePassTransactionRequest;
use App\Services\MeAppApiService\Http\Resources\Provider\VoucherTransactionResource;
use Dedoc\Scramble\Attributes\Group;
use Throwable;

#[Group('VoucherPasses')]
class PassTransactionsController extends Controller
{
    use ResolvesVoucherPassCheckout;

    /**
     * Make a payment or redeem a reservation using this pass.
     *
     * @param StorePassTransactionRequest $request
     * @param string $pass_code
     * @throws Throwable
     * @return VoucherTransactionResource
     */
    public function store(StorePassTransactionRequest $request, string $pass_code): VoucherTransactionResource
    {
        $checkout = $this->resolvePassCheckout($request, $pass_code);
        $request->throttlePayment();

        return VoucherTransactionResource::create($checkout->submitPayment($request->validated()));
    }
}
