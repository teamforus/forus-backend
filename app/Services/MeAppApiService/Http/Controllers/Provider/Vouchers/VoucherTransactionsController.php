<?php

namespace App\Services\MeAppApiService\Http\Controllers\Provider\Vouchers;

use App\Http\Controllers\Controller;
use App\Models\Voucher;
use App\Services\MeAppApiService\Http\Controllers\Provider\Traits\ResolvesDirectVoucherCheckout;
use App\Services\MeAppApiService\Http\Requests\Provider\Vouchers\StoreVoucherTransactionRequest;
use App\Services\MeAppApiService\Http\Resources\Provider\VoucherTransactionResource;
use Dedoc\Scramble\Attributes\Group;
use Throwable;

#[Group('Vouchers')]
class VoucherTransactionsController extends Controller
{
    use ResolvesDirectVoucherCheckout;

    /**
     * Create a voucher payment.
     *
     * @param StoreVoucherTransactionRequest $request
     * @param Voucher $voucher
     * @throws Throwable
     * @return VoucherTransactionResource
     */
    public function store(
        StoreVoucherTransactionRequest $request,
        Voucher $voucher
    ): VoucherTransactionResource {
        $checkout = $this->resolveVoucherCheckout($request, $voucher);
        $request->throttlePayment();

        return VoucherTransactionResource::create($checkout->submitPayment($request->validated()));
    }
}
