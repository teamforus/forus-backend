<?php

namespace App\Services\MeAppApiService\Http\Controllers\Provider\Vouchers;

use App\Http\Controllers\Controller;
use App\Models\Voucher;
use App\Services\MeAppApiService\Http\Controllers\Provider\Traits\ResolvesDirectVoucherCheckout;
use App\Services\MeAppApiService\Http\Requests\Provider\Vouchers\IndexVoucherCheckoutRequest;
use App\Services\MeAppApiService\Http\Requests\Provider\Vouchers\QuoteVoucherProductRequest;
use App\Services\MeAppApiService\Http\Resources\Provider\Checkout\CheckoutProductResource;
use App\Services\MeAppApiService\Http\Resources\Provider\Checkout\VoucherProductQuoteResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

#[Group('Vouchers')]
class VoucherProductsController extends Controller
{
    use ResolvesDirectVoucherCheckout;

    /**
     * List products available with this voucher.
     *
     * @param IndexVoucherCheckoutRequest $request
     * @param Voucher $voucher
     * @return AnonymousResourceCollection
     */
    public function index(IndexVoucherCheckoutRequest $request, Voucher $voucher): AnonymousResourceCollection
    {
        $checkout = $this->resolveVoucherCheckout($request, $voucher);
        $checkout->ensureHasAvailableActions();

        $query = $checkout->purchasableProducts()->orderBy('name')->orderBy('id');

        return CheckoutProductResource::queryCollection($query, $request);
    }

    /**
     * Get the payment breakdown for this voucher and product.
     *
     * @param QuoteVoucherProductRequest $request
     * @param Voucher $voucher_address_or_physical_code
     * @param string $product_id
     * @throws ValidationException
     * @return VoucherProductQuoteResource
     */
    public function quote(
        QuoteVoucherProductRequest $request,
        Voucher $voucher_address_or_physical_code,
        string $product_id,
    ): VoucherProductQuoteResource {
        $checkout = $this->resolveVoucherCheckout($request, $voucher_address_or_physical_code);

        return new VoucherProductQuoteResource($checkout->quote($product_id, $request->validated('checkout_price')));
    }
}
