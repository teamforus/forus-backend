<?php

namespace App\Services\MeAppApiService\Http\Resources\Provider\VoucherPasses;

use App\Models\Product;
use App\Models\Voucher;
use App\Modules\Voucher\Services\ProviderCheckoutService;
use App\Services\MeAppApiService\Http\Resources\Provider\Checkout\VoucherProductQuoteResource;
use Illuminate\Http\Request;

/**
 * @property-read Voucher $resource
 */
class PassProductVoucherChoiceResource extends PassBudgetVoucherResource
{
    protected Product $product;
    protected string $price;

    /**
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        $voucher = $this->resource;
        $quote = ProviderCheckoutService::quoteForProductPurchase($voucher, $this->product, $this->price);

        return [
            ...parent::toArray($request),
            'type' => $voucher->type,
            ...(new VoucherProductQuoteResource($quote))->toArray($request),
        ];
    }
}
