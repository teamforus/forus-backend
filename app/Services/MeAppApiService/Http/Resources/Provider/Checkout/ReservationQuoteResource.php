<?php

namespace App\Services\MeAppApiService\Http\Resources\Provider\Checkout;

use App\Modules\Voucher\Data\ReservationRedemptionQuote;
use App\Services\MeAppApiService\Http\Resources\MobileBaseJsonResource;
use Illuminate\Http\Request;

/**
 * @property-read ReservationRedemptionQuote $resource
 */
class ReservationQuoteResource extends MobileBaseJsonResource
{
    /**
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        return [
            'price_after_discount' => $this->resource->priceAfterDiscount,
            ...(new VoucherProductQuoteResource($this->resource->payment))->toArray($request),
        ];
    }
}
