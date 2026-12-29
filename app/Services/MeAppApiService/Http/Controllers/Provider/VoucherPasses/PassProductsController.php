<?php

namespace App\Services\MeAppApiService\Http\Controllers\Provider\VoucherPasses;

use App\Http\Controllers\Controller;
use App\Modules\Voucher\Data\ProviderProductQuote;
use App\Services\MeAppApiService\Http\Controllers\Provider\Traits\ResolvesVoucherPassCheckout;
use App\Services\MeAppApiService\Http\Requests\Provider\VoucherPasses\IndexPassCheckoutRequest;
use App\Services\MeAppApiService\Http\Requests\Provider\VoucherPasses\IndexPassProductVoucherChoicesRequest;
use App\Services\MeAppApiService\Http\Resources\Provider\Checkout\CheckoutProductResource;
use App\Services\MeAppApiService\Http\Resources\Provider\VoucherPasses\PassProductVoucherChoiceResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('VoucherPasses')]
class PassProductsController extends Controller
{
    use ResolvesVoucherPassCheckout;

    /**
     * List products available with this pass.
     *
     * @param IndexPassCheckoutRequest $request
     * @param string $pass_code
     * @return AnonymousResourceCollection
     */
    public function index(IndexPassCheckoutRequest $request, string $pass_code): AnonymousResourceCollection
    {
        $checkout = $this->resolvePassCheckout($request, $pass_code);
        $products = $checkout->purchasableProducts()->orderBy('name')->orderBy('id');

        return CheckoutProductResource::queryCollection($products, $request);
    }

    /**
     * List voucher choices for this product.
     *
     * @param IndexPassProductVoucherChoicesRequest $request
     * @param string $pass_code
     * @param string $product_id
     * @return AnonymousResourceCollection
     */
    public function vouchers(
        IndexPassProductVoucherChoicesRequest $request,
        string $pass_code,
        string $product_id,
    ): AnonymousResourceCollection {
        $checkout = $this->resolvePassCheckout($request, $pass_code);
        $product = $checkout->findProviderProductOrFail($product_id);
        $salePrice = ProviderProductQuote::salePriceForProduct($product, $request->validated('checkout_price'));

        return PassProductVoucherChoiceResource::queryCollection(
            $checkout->vouchersForProduct($product, $salePrice)->orderBy('id'),
            $request,
            ['product' => $product, 'price' => $salePrice],
        );
    }
}
